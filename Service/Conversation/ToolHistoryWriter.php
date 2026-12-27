<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Conversation;

use MagoAssistant\Mago\Api\ConversationRepositoryInterface;

/**
 * Stores the tool calls of a turn with their results, so the conversation replayed on the next turns
 * shows the AI what it looked up and what the admin cancelled. Without results the replay drops the
 * calls: the AI then said it skipped a preview it ran, called its own findings made up, and offered a
 * change again that the admin had just cancelled. ReplayHistory decides how long reads go back.
 */
class ToolHistoryWriter
{
    /**
     * The result each call of a rejected proposal gets. It keeps the call in the history the AI is
     * shown, so it knows the admin cancelled it.
     */
    public const REJECTED_RESULT = [
        'rejected_by_admin' => true,
        'note' => 'The admin cancelled this change on the confirmation card; nothing was changed. '
            . 'Do not propose it again unless the admin asks for it.',
    ];

    public function __construct(
        private readonly ConversationRepositoryInterface $conversationRepository
    ) {
    }

    /**
     * The reads of the turn, as ChatService returned them under stored_reads, ahead of the row of
     * the answer or card that is stored next
     *
     * @param array<string, mixed> $result What ChatService returned for the turn
     */
    public function storeReads(int $conversationId, array $result): void
    {
        $reads = $result['stored_reads'] ?? null;
        if (!is_array($reads) || empty($reads['tool_calls'])) {
            return;
        }

        $this->conversationRepository->addMessage($conversationId, 'assistant', '', $reads['tool_calls'], false);
        foreach ((array)($reads['results'] ?? []) as $toolCallId => $content) {
            $this->conversationRepository->addMessage($conversationId, 'tool', (string)$content, null, false, (string)$toolCallId);
        }
    }

    /**
     * A result per call of the rejected proposal, stored right after it. A card further up, with
     * messages after it, gets none: its result would land at the end of the conversation, away from
     * its call, and providers refuse that order on every later turn. Without a result the replay
     * leaves the call out, as before (like ProposalSuperseder does).
     *
     * @param array<string, mixed> $proposal The rejected proposal row
     */
    public function storeRejection(int $conversationId, array $proposal): void
    {
        $messages = $this->conversationRepository->getMessages($conversationId);
        $newest = $messages === [] ? null : $messages[array_key_last($messages)];
        if ((int)($newest['entity_id'] ?? 0) !== (int)($proposal['entity_id'] ?? -1)) {
            return;
        }

        $toolCalls = $proposal['tool_calls'] ?? [];
        if (is_string($toolCalls)) {
            $toolCalls = json_decode($toolCalls, true);
        }
        $ids = array_filter(array_map(
            static fn (mixed $toolCall): string => is_array($toolCall) ? (string)($toolCall['id'] ?? '') : '',
            is_array($toolCalls) ? $toolCalls : []
        ), static fn (string $id): bool => $id !== '');
        foreach ($ids as $toolCallId) {
            $this->conversationRepository->addMessage(
                $conversationId,
                'tool',
                (string)json_encode(self::REJECTED_RESULT, JSON_UNESCAPED_SLASHES),
                null,
                false,
                $toolCallId
            );
        }
    }
}
