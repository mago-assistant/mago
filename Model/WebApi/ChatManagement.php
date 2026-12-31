<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\WebApi;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\ChatServiceInterface;
use MagoAssistant\Mago\Api\Conversation\ConversationPolicyInterface;
use MagoAssistant\Mago\Api\ConversationRepositoryInterface;
use MagoAssistant\Mago\Api\WebApi\ChatManagementInterface;
use MagoAssistant\Mago\Model\Conversation\ConfirmRequest;
use MagoAssistant\Mago\Service\Ai\ChatService;
use MagoAssistant\Mago\Service\Conversation\ConfirmationClaim;
use MagoAssistant\Mago\Service\Conversation\ListedConversations;
use MagoAssistant\Mago\Service\Conversation\ProposalSuperseder;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Media\ImageAttachmentValidator;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;
use MagoAssistant\Mago\Service\Conversation\ToolHistoryWriter;
use MagoAssistant\Mago\Service\Conversation\ReplayHistory;

class ChatManagement implements ChatManagementInterface
{
    private const ROLE_TOOL = 'tool';

    public function __construct(
        private readonly ChatServiceInterface $chatService,
        private readonly ConversationRepositoryInterface $conversationRepository,
        private readonly UserContextInterface $userContext,
        private readonly Json $json,
        private readonly ErrorReporter $errorReporter,
        private readonly PrivacyService $privacyService,
        private readonly ConfirmationClaim $confirmationClaim,
        private readonly ListedConversations $listedConversations,
        private readonly ConversationPolicyInterface $conversationPolicy,
        private readonly ProposalSuperseder $proposalSuperseder,
        private readonly ImageAttachmentValidator $imageAttachmentValidator,
        private readonly ToolHistoryWriter $toolHistoryWriter,
        private readonly ReplayHistory $replayHistory
    ) {
    }

    public function sendMessage(string $message, ?int $conversationId = null): string
    {
        try {
            $adminUserId = $this->requireAdminUserId();

            $isNewConversation = !$conversationId;
            if (!$conversationId) {
                $conversationId = $this->conversationRepository->create($adminUserId);
            } else {
                // Reject posting into another admin's conversation
                $this->conversationRepository->getByIdForUser($conversationId, $adminUserId);
                // Before anything is written: no message, no title
                $this->conversationPolicy->assertWritable($conversationId, $adminUserId);
            }

            // Same treatment as the Stream controller (#97 decision 1): the stored copy is
            // tokenised, the title derives from the scrubbed text.
            $this->privacyService->beginConversation($conversationId);
            $message = $this->privacyService->scrubText($message);
            if ($isNewConversation) {
                $this->conversationRepository->updateTitle(
                    $conversationId,
                    $this->privacyService->safeTitle($message)
                );
            }
            // A new message moves past every open proposal, here like in the Stream controller (#332)
            if (!$isNewConversation) {
                $this->proposalSuperseder->supersedePendingProposals($conversationId, $adminUserId);
            }
            $this->conversationRepository->addMessage($conversationId, 'user', $message);

            $messages = $this->conversationRepository->getMessages($conversationId);
            $formattedMessages = $this->formatMessagesForAi($messages);

            $response = $this->chatService->processMessage($formattedMessages, $conversationId, $adminUserId);

            $pendingConfirmation = !empty($response['pending_confirmation']);
            $this->toolHistoryWriter->storeReads($conversationId, $response);
            $messageId = $this->conversationRepository->addMessage(
                $conversationId,
                'assistant',
                $response['content'] ?? '',
                $response['tool_calls'] ?? null,
                $pendingConfirmation
            );

            // Display copies for the caller (#97 decision 5); stored copies stay tokenised, and the
            // canonical tool_calls stay tokenised too so a confirm re-reads them from the store.
            $toolCallsDisplay = [];
            foreach (($response['tool_calls'] ?? []) as $tc) {
                $tc['input'] = $this->privacyService->rehydrateArguments($tc['input'] ?? []);
                $toolCallsDisplay[] = $this->withDisplayStatus($this->withDisplayImpacts($this->withDisplayCalls($tc)));
            }

            return $this->toJson([
                'conversation_id' => $conversationId,
                'message_id' => $messageId,
                'content' => $this->privacyService->displayText((string)($response['content'] ?? '')),
                'tool_calls' => $response['tool_calls'] ?? [],
                'tool_calls_display' => $toolCallsDisplay,
                'pending_confirmation' => $pendingConfirmation,
            ]);
        } catch (\Throwable $e) {
            return $this->toJson(['error' => $this->errorReporter->report('ChatManagement::sendMessage', $e)]);
        }
    }

    public function getConversations(): string
    {
        try {
            $adminUserId = $this->requireAdminUserId();
            $conversations = $this->listedConversations->forUser($adminUserId);
            return $this->toJson(['conversations' => $conversations]);
        } catch (\Throwable $e) {
            return $this->toJson(['error' => $this->errorReporter->report('ChatManagement::getConversations', $e)]);
        }
    }

    public function getConversation(int $conversationId): string
    {
        try {
            $adminUserId = $this->requireAdminUserId();
            $conversation = $this->conversationRepository->getByIdForUser($conversationId, $adminUserId);
            $messages = $this->conversationRepository->getMessages($conversationId);

            // Stored copies are tokenised; rehydrate for the caller like the panel's Load does
            // (#97 decision 5). The list endpoint keeps tokenised titles: rehydrating would need a
            // vault bind per row, and a token in a list title is privacy-safe.
            $this->privacyService->beginConversation($conversationId);
            $conversation['title'] = $this->privacyService->displayText((string)($conversation['title'] ?? ''));
            foreach ($messages as $index => $message) {
                // What a lookup returned goes back as stored, tokenised: the admin never saw it as
                // such, and it can hold customer data the answer only referred to
                if (isset($message['content']) && is_string($message['content']) && ($message['role'] ?? '') !== self::ROLE_TOOL) {
                    $messages[$index]['content'] = $this->privacyService->displayText($message['content']);
                }
                $messages[$index]['tool_calls'] = $this->storedToolCallsForDisplay($message['tool_calls'] ?? null);
                if (array_key_exists('attachments', $message) && $message['attachments'] !== null) {
                    $decoded = $this->imageAttachmentValidator->decodeStored($message['attachments']);
                    $messages[$index]['attachments'] = $this->imageAttachmentValidator->summarize($decoded);
                }
            }
            $conversation['messages'] = $messages;

            return $this->toJson($conversation);
        } catch (\Throwable $e) {
            return $this->toJson(['error' => $this->errorReporter->report('ChatManagement::getConversation', $e)]);
        }
    }

    /**
     * Stored tool calls with their impact and caution lines rehydrated. The lines are persisted
     * concealed to vault tokens (audit 2026-11-02 finding 2), but a REST caller rebuilding a
     * confirmation card from this response has no token map, so it must get the real values the
     * way the admin panel does on reload; confirmAction's acknowledgement assumes the caller could
     * read them. The input stays tokenised: it is the canonical copy a confirm re-reads from the
     * store, and it was tokenised in this response before the lines were.
     */
    private function storedToolCallsForDisplay(mixed $storedToolCalls): mixed
    {
        if (!is_string($storedToolCalls) || $storedToolCalls === '') {
            return $storedToolCalls;
        }

        try {
            $toolCalls = $this->json->unserialize($storedToolCalls);
        } catch (\InvalidArgumentException) {
            return $storedToolCalls;
        }
        if (!is_array($toolCalls)) {
            return $storedToolCalls;
        }

        return $this->json->serialize(array_map(
            fn (mixed $toolCall): mixed => is_array($toolCall)
                ? $this->withDisplayStatus($this->withDisplayImpacts($this->withDisplayCalls($toolCall)))
                : $toolCall,
            $toolCalls
        ));
    }

    /**
     * One tool call with the line drawn for it rehydrated: it quotes the arguments the model sent.
     *
     * @param array<string, mixed> $toolCall
     * @return array<string, mixed>
     */
    private function withDisplayStatus(array $toolCall): array
    {
        foreach (['status_message', 'status_done_message', 'status_error'] as $key) {
            if (is_string($toolCall[$key] ?? null)) {
                $toolCall[$key] = $this->privacyService->displayText($toolCall[$key]);
            }
        }

        return $toolCall;
    }

    /**
     * One tool call with its impact and caution lines rehydrated for display. An unresolved token
     * shows the neutral label, never raw token grammar (#97 decision 5); a non-string line in a
     * stored row is dropped rather than fatal.
     *
     * @param array<string, mixed> $toolCall
     * @return array<string, mixed>
     */
    private function withDisplayImpacts(array $toolCall): array
    {
        if (!isset($toolCall['impacts']) || !is_array($toolCall['impacts'])) {
            return $toolCall;
        }

        $toolCall['impacts'] = array_map(
            $this->privacyService->displayText(...),
            array_values(array_filter($toolCall['impacts'], 'is_string'))
        );

        return $toolCall;
    }

    /**
     * One tool call with the calls its tool previewed for the card rehydrated for display. They are
     * stored with their tokens, like the impact lines, and like those they are read by the person
     * who confirms the write; the canonical input next to them stays tokenised.
     *
     * @param array<string, mixed> $toolCall
     * @return array<string, mixed>
     */
    private function withDisplayCalls(array $toolCall): array
    {
        if (!isset($toolCall['calls']) || !is_array($toolCall['calls'])) {
            return $toolCall;
        }

        $calls = [];
        foreach ($toolCall['calls'] as $call) {
            if (is_array($call) && is_string($call['path'] ?? null)) {
                // In the route a value stands encoded, as the call sends it
                $call['path'] = strtr($call['path'], array_map(
                    'rawurlencode',
                    $this->privacyService->tokenValues($call['path'])
                ));
            }
            $calls[] = $call;
        }
        $toolCall['calls'] = $this->privacyService->rehydrateArguments($calls);

        return $toolCall;
    }

    public function deleteConversation(int $conversationId): string
    {
        try {
            $adminUserId = $this->requireAdminUserId();
            $this->conversationRepository->delete($conversationId, $adminUserId);
            return $this->toJson(['success' => true]);
        } catch (\Throwable $e) {
            return $this->toJson(['error' => $this->errorReporter->report('ChatManagement::deleteConversation', $e)]);
        }
    }

    public function confirmAction(int $messageId, bool $acknowledged = false, ?array $toolCallIds = null): string
    {
        try {
            $adminUserId = $this->requireAdminUserId();
            $selectedIds = $toolCallIds === null ? null : array_values(array_map('strval', $toolCallIds));
            // Same claim as the admin panel's Confirm, so the two cannot both run one proposal,
            // and the same selection rule: a multi-call proposal only runs the named calls (#332)
            $message = $this->confirmationClaim->claimToConfirm(
                new ConfirmRequest($messageId, $acknowledged, $selectedIds),
                $adminUserId
            );

            $toolCalls = $message['tool_calls'] ?? [];
            if (is_string($toolCalls)) {
                $toolCalls = $this->json->unserialize($toolCalls);
            }

            /** @var ChatService $chatService */
            $chatService = $this->chatService;
            $conversationId = (int)$message['conversation_id'];
            $results = $chatService->executeConfirmedTools($toolCalls, $adminUserId, null, $selectedIds, $conversationId);

            $this->conversationRepository->resolveConfirmation($messageId, true, $adminUserId);
            foreach ($results as $toolCallId => $result) {
                // Store the tool result against its call id (cast: a numeric id arrives as an int key).
                $this->conversationRepository->addMessage(
                    $conversationId,
                    'tool',
                    $this->toJson($result),
                    null,
                    false,
                    (string)$toolCallId
                );
            }

            // Get follow-up response from AI
            $messages = $this->conversationRepository->getMessages($conversationId);
            $formattedMessages = $this->formatMessagesForAi($messages);
            $response = $this->chatService->processMessage($formattedMessages, $conversationId, $adminUserId);
            $this->toolHistoryWriter->storeReads($conversationId, $response);

            $responseMessageId = $this->conversationRepository->addMessage(
                $conversationId,
                'assistant',
                $response['content'] ?? ''
            );

            return $this->toJson([
                'success' => true,
                'message_id' => $responseMessageId,
                'content' => $this->privacyService->displayText((string)($response['content'] ?? '')),
                'tool_results' => $results,
            ]);
        } catch (\Throwable $e) {
            return $this->toJson(['error' => $this->errorReporter->report('ChatManagement::confirmAction', $e)]);
        }
    }

    public function rejectAction(int $messageId): string
    {
        try {
            $adminUserId = $this->requireAdminUserId();
            $message = $this->confirmationClaim->claimToReject($messageId, $adminUserId);

            $conversationId = (int)$message['conversation_id'];
            $this->toolHistoryWriter->storeRejection($conversationId, $message);

            $this->conversationRepository->addMessage(
                $conversationId,
                'assistant',
                'The action was rejected by the user. No changes were made.'
            );

            return $this->toJson(['success' => true, 'message' => 'Action rejected']);
        } catch (\Throwable $e) {
            return $this->toJson(['error' => $this->errorReporter->report('ChatManagement::rejectAction', $e)]);
        }
    }

    /**
     * Non-admin user types (integration tokens) get ids from other tables that can
     * collide with admin_user ids, so they must not select per-user skill permissions
     * or own conversations. These endpoints therefore require an admin token.
     *
     * @return int
     * @throws AuthorizationException
     */
    private function requireAdminUserId(): int
    {
        $adminUserId = (int)$this->userContext->getUserId();
        if ((int)$this->userContext->getUserType() !== UserContextInterface::USER_TYPE_ADMIN || !$adminUserId) {
            throw new AuthorizationException(__('This endpoint requires an admin user token.'));
        }

        return $adminUserId;
    }

    /**
     * The stored conversation as the AI is shown it: a tool call only with its result, like the
     * panel's Stream and Confirm controllers replay it (ReplayHistory)
     *
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, array<string, mixed>>
     */
    private function formatMessagesForAi(array $messages): array
    {
        $answered = $this->replayHistory->answeredCallIds($messages);
        $formatted = [];
        foreach ($messages as $msg) {
            $entry = ['role' => $msg['role'], 'content' => $msg['content'] ?? ''];
            if (($msg['role'] ?? '') === 'tool' && !isset($answered[(string)($msg['tool_call_id'] ?? '')])) {
                continue;
            }
            if (($msg['role'] ?? '') === 'tool') {
                $entry['tool_call_id'] = (string)$msg['tool_call_id'];
            }
            $toolCalls = $this->answeredCalls($msg['tool_calls'] ?? null, $answered);
            if ($toolCalls !== []) {
                $entry['tool_calls'] = $toolCalls;
            }
            if ($toolCalls === [] && !empty($msg['tool_calls']) && trim((string)$entry['content']) === '') {
                continue;
            }
            $formatted[] = $entry;
        }

        return $formatted;
    }

    /**
     * The calls of a stored row when every one of them has its result; otherwise none, because a
     * provider refuses a call without its result
     *
     * @param array<string, true> $answered
     * @return list<array<string, mixed>>
     */
    private function answeredCalls(mixed $toolCalls, array $answered): array
    {
        if (is_string($toolCalls)) {
            $toolCalls = json_decode($toolCalls, true);
        }
        if (!is_array($toolCalls) || $toolCalls === []) {
            return [];
        }
        $calls = array_values(array_filter($toolCalls, 'is_array'));
        $isResolved = array_filter($calls, static fn (array $call): bool => !isset($answered[(string)($call['id'] ?? '')])) === [];

        return $isResolved ? $calls : [];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function toJson(array $payload): string
    {
        return (string)$this->json->serialize($payload);
    }
}
