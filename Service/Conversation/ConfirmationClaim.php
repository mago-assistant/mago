<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Conversation;

use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\Conversation\ConversationNotWritableException;
use MagoAssistant\Mago\Api\Conversation\ConversationPolicyInterface;
use MagoAssistant\Mago\Api\ConversationRepositoryInterface;
use MagoAssistant\Mago\Model\Conversation\ConfirmationAlreadyHandledException;
use MagoAssistant\Mago\Model\Conversation\ConfirmationExpiredException;
use MagoAssistant\Mago\Model\Conversation\ConfirmationNotAcknowledgedException;
use MagoAssistant\Mago\Model\Conversation\ConfirmationSelectionMismatchException;
use MagoAssistant\Mago\Model\Conversation\ConfirmationSelectionRequiredException;
use MagoAssistant\Mago\Model\Conversation\ConfirmationSupersededException;
use MagoAssistant\Mago\Model\Conversation\ConfirmationUnavailableException;
use MagoAssistant\Mago\Model\Conversation\ConfirmRequest;
use MagoAssistant\Mago\Model\Conversation\ConversationNotFoundException;

/**
 * Takes a pending write for exactly one request before anything runs.
 *
 * Reading the flag and clearing it after the writes left a window in which a double submit, or
 * the panel and the REST API at once, both saw it set and both ran the same credit memo or
 * coupon. The flag is now cleared first in one conditional update, and only the request that
 * cleared it goes on. The admin panel and the WebApi share this so neither can skip it.
 *
 * A write the card asks to acknowledge (no undo, or a caution) is only claimed when the request
 * says the admin ticked that box. The checkbox alone lived in the browser, so a crafted request
 * or a REST call ran the write without it. The flags are read off the stored proposal, the same
 * copy the card was drawn from: worked out again here they could differ from what the card
 * showed (a caution that reads the store, a row stored before the flags existed) and leave a card
 * without a checkbox that the server never accepts.
 */
class ConfirmationClaim
{
    /**
     * A proposal older than this is not run: the card the admin approves may no longer match the store
     */
    public const MAX_AGE_SECONDS = 3600;

    public function __construct(
        private readonly ConversationRepositoryInterface $conversationRepository,
        private readonly Json $json,
        private readonly ConversationPolicyInterface $conversationPolicy
    ) {
    }

    /**
     * Claim a pending write to run it
     *
     * @param ConfirmRequest $request The proposal, its acknowledgement and the ticked calls, as sent
     * @param int $adminUserId
     * @return array<string, mixed> The message row that asked for confirmation
     * @throws ConversationNotFoundException when the message is missing or belongs to another admin
     * @throws ConfirmationSelectionRequiredException when a multi-call proposal is confirmed without ids
     * @throws ConfirmationNotAcknowledgedException when a write that needs the acknowledgement lacks it
     * @throws ConfirmationAlreadyHandledException when another request confirmed or rejected it first
     * @throws ConfirmationExpiredException when it was proposed more than MAX_AGE_SECONDS ago
     */
    public function claimToConfirm(ConfirmRequest $request, int $adminUserId): array
    {
        $messageId = $request->messageId;
        $message = $this->conversationRepository->getMessageForUser($messageId, $adminUserId);
        $this->assertConversationWritable($message, $adminUserId);
        // "No ids" may not mean "run them all" on a tick list: the card says nothing is ticked for
        // you, so a request without a selection ran actions nobody chose (#332). Checked before the
        // claim, like the acknowledgement, so the proposal stays pending for a retry that picks.
        if ($request->selectedIds === null && $this->holdsSeveralCalls($message)) {
            throw new ConfirmationSelectionRequiredException();
        }
        // An empty selection, or one with an id the proposal does not hold, would still claim the
        // proposal, skip the unnamed actions and report success, so an empty default list or a
        // typo burnt the card or half-ran it (#332 review). Refused before the claim, like the
        // missing selection above.
        if ($this->selectionMismatches($message, $request->selectedIds)) {
            throw new ConfirmationSelectionMismatchException();
        }
        // Checked before the claim, so a refused request leaves the card pending for a ticked retry.
        // A proposal past its hour cannot be retried at all, so that refusal says so instead.
        if (!$request->acknowledged && $this->needsAcknowledgement($message, $request->selectedIds)) {
            throw $this->isExpired($messageId, $adminUserId)
                ? new ConfirmationExpiredException()
                : new ConfirmationNotAcknowledgedException();
        }
        if ($this->conversationRepository->claimPendingConfirmation($messageId, $adminUserId, self::MAX_AGE_SECONDS)) {
            return $message;
        }
        if ($this->isStillPending($messageId, $adminUserId)) {
            throw new ConfirmationExpiredException();
        }

        throw $this->handledException($message);
    }

    /**
     * Close a claimed proposal without executing it. Resolve every original tool id before adding
     * the replacement so the provider can replay both turns. A no-op needs only an explanation.
     *
     * @param array<string, mixed> $message
     * @return array{message_id: int, tool_results: array<array-key, array<string, mixed>>}
     */
    public function retireChanged(
        ConfirmRequest $request,
        int $adminUserId,
        array $message,
        ConfirmationChanged $change
    ): array {
        $conversationId = (int)$message['conversation_id'];
        $calls = $this->toolCallsOf($message);
        $results = [];
        foreach ($calls as $index => $call) {
            $id = (string)$call['id'];
            $selected = $request->selectedIds === null || in_array($id, $request->selectedIds, true);
            $calls[$index]['status'] = $selected ? ProposalSuperseder::SUPERSEDED_STATUS : 'skipped';
            $results[$id] = [
                'skipped' => true,
                'reason' => $selected ? $change->getMessage() : 'The user chose not to run this action.',
            ];
        }
        $this->conversationRepository->resolveConfirmation($request->messageId, false, $adminUserId, $calls);
        foreach ($results as $id => $result) {
            $this->conversationRepository->addMessage(
                $conversationId,
                'tool',
                (string)$this->json->serialize($result),
                null,
                false,
                (string)$id
            );
        }
        $messageId = $this->conversationRepository->addMessage(
            $conversationId,
            'assistant',
            $change->getMessage(),
            $change->toolCalls ?: null,
            $change->toolCalls !== []
        );

        return ['message_id' => $messageId, 'tool_results' => $results];
    }

    /**
     * Claim a pending write to decline it. Declining runs nothing, so an expired proposal can
     * still be declined, which is how the admin clears it.
     *
     * @return array<string, mixed> The message row that asked for confirmation
     * @throws ConversationNotFoundException when the message is missing or belongs to another admin
     * @throws ConfirmationAlreadyHandledException when another request confirmed or rejected it first
     */
    public function claimToReject(int $messageId, int $adminUserId): array
    {
        $message = $this->conversationRepository->getMessageForUser($messageId, $adminUserId);
        $this->assertConversationWritable($message, $adminUserId);
        if ($this->conversationRepository->claimPendingConfirmation($messageId, $adminUserId)) {
            return $message;
        }

        throw $this->handledException($message);
    }

    /**
     * Why a claim found nothing pending: superseded by a newer message, or genuinely handled.
     * "Nothing was run again" on a superseded proposal reads as if it ran once; it never ran.
     *
     * @param array<string, mixed> $message
     */
    private function handledException(array $message): ConfirmationUnavailableException
    {
        $isSuperseded = array_filter(
            $this->toolCallsOf($message),
            static fn (array $toolCall): bool =>
                ($toolCall['status'] ?? '') === ProposalSuperseder::SUPERSEDED_STATUS
        ) !== [];

        return $isSuperseded ? new ConfirmationSupersededException() : new ConfirmationAlreadyHandledException();
    }

    /**
     * Whether a sent selection is empty or names an id the proposal does not hold. A missing
     * selection is not a selection; an unanswered proposal is judged, a handled one falls through
     * to the claim, which reports why.
     *
     * @param array<string, mixed> $message
     * @param string[]|null $selectedIds
     */
    private function selectionMismatches(array $message, ?array $selectedIds): bool
    {
        if ($selectedIds === null || empty($message['pending_confirmation'])) {
            return false;
        }
        if ($selectedIds === []) {
            return true;
        }
        $callIds = array_filter(array_map(
            static fn (array $toolCall): string => (string)($toolCall['id'] ?? ''),
            $this->toolCallsOf($message)
        ), static fn (string $id): bool => $id !== '');

        return array_diff($selectedIds, $callIds) !== [];
    }

    /**
     * Whether the proposal holds more than one call the admin was asked about. Only calls with a
     * stored description count: describedConfirmationCalls() describes exactly the calls the card
     * lists, and a read carried through undescribed was never anyone's to tick, so refusing over it
     * would block the single card that legitimately sends no ids. A row where no call carries a
     * description was stored before the descriptions existed; every call counts there, so a legacy
     * tick list cannot be run in full without a selection either.
     *
     * @param array<string, mixed> $message
     */
    private function holdsSeveralCalls(array $message): bool
    {
        // A handled proposal runs nothing either way; the claim below reports why
        if (empty($message['pending_confirmation'])) {
            return false;
        }

        $toolCalls = $this->toolCallsOf($message);
        $describedCalls = array_filter(
            $toolCalls,
            static fn (array $toolCall): bool => isset($toolCall['description'])
        );

        return count($describedCalls === [] ? $toolCalls : $describedCalls) > 1;
    }

    /**
     * @param array<string, mixed> $message
     * @return array<int, array<string, mixed>>
     */
    private function toolCallsOf(array $message): array
    {
        $toolCalls = $message['tool_calls'] ?? [];
        if (is_string($toolCalls)) {
            $toolCalls = $this->json->unserialize($toolCalls);
        }

        return is_array($toolCalls) ? $toolCalls : [];
    }

    /**
     * Asked before the claim, so a refusal leaves the card pending instead of consuming it
     *
     * @param array<string, mixed> $message
     * @throws ConversationNotWritableException when a conversation policy refuses the conversation
     */
    private function assertConversationWritable(array $message, int $adminUserId): void
    {
        $this->conversationPolicy->assertWritable((int)$message['conversation_id'], $adminUserId);
    }

    /**
     * @param array<string, mixed> $message
     * @param string[]|null $selectedIds
     */
    private function needsAcknowledgement(array $message, ?array $selectedIds): bool
    {
        // A handled proposal runs nothing either way; the claim below reports why
        if (empty($message['pending_confirmation'])) {
            return false;
        }

        return array_filter(
            $this->toolCallsOf($message),
            static fn (array $toolCall): bool => ($selectedIds === null
                    || in_array((string)($toolCall['id'] ?? ''), $selectedIds, true))
                && (!empty($toolCall['irreversible']) || !empty($toolCall['caution']))
        ) !== [];
    }

    private function isExpired(int $messageId, int $adminUserId): bool
    {
        return $this->conversationRepository->isPendingConfirmationExpired(
            $messageId,
            $adminUserId,
            self::MAX_AGE_SECONDS
        );
    }

    private function isStillPending(int $messageId, int $adminUserId): bool
    {
        return (bool)($this->conversationRepository->getMessageForUser($messageId, $adminUserId)['pending_confirmation'] ?? false);
    }
}
