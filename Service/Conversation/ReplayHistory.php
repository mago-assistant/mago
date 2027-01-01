<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Conversation;

use MagoAssistant\Mago\Service\Ai\ChatService;

/**
 * Which stored tool calls go back to the AI with their results when a conversation is replayed.
 * A call only goes back with its result; one without a result is dropped. Reads are stored with
 * their results so the AI remembers what it looked up, but only for the last turns: older reads
 * are dropped like before, so a long conversation does not send every lookup again on each turn.
 * Reads that led up to a write age with that write, not from when they ran: a preview followed by a
 * question or two still goes back with the write that used it, or the AI calls its own findings
 * unverified. Only a read that still goes back when the write comes ages with it.
 */
class ReplayHistory
{
    /** Stored reads are replayed while at most this many admin messages came after them */
    public const READ_TURNS_KEPT = 2;

    /**
     * @param array<int, array<string, mixed>> $messages The stored conversation, oldest first
     * @return array<string, true> The tool call ids to replay with their results
     */
    public function answeredCallIds(array $messages): array
    {
        $answered = [];
        foreach ($messages as $message) {
            // Not empty(): a provider like Ollama numbers its calls "0", "1", and "0" is an id
            if (($message['role'] ?? '') === 'tool' && (string)($message['tool_call_id'] ?? '') !== '') {
                $answered[(string)$message['tool_call_id']] = true;
            }
        }

        return array_diff_key($answered, array_flip($this->outdatedReadIds($messages)));
    }

    /**
     * One pass from the end counts the admin messages after each row and finds the nearest write,
     * so a long conversation is read once and not once per lookup in it.
     *
     * @param array<int, array<string, mixed>> $messages
     * @return list<string>
     */
    private function outdatedReadIds(array $messages): array
    {
        $messages = array_values($messages);
        $count = count($messages);
        /** @var array<int, int> $usersFrom admin messages at this index or after it */
        $usersFrom = [$count => 0];
        /** @var array<int, int|null> $writeFrom the first write at this index or after it */
        $writeFrom = [$count => null];
        for ($index = $count - 1; $index >= 0; $index--) {
            $usersFrom[$index] = $usersFrom[$index + 1] + (($messages[$index]['role'] ?? '') === 'user' ? 1 : 0);
            $writeFrom[$index] = $this->hasWrite($messages[$index]) ? $index : $writeFrom[$index + 1];
        }

        $outdated = [];
        foreach ($messages as $index => $message) {
            $readIds = $this->storedReadIds($message);
            if ($readIds !== [] && $usersFrom[$this->ageFrom($index, $usersFrom, $writeFrom) + 1] > self::READ_TURNS_KEPT) {
                array_push($outdated, ...$readIds);
            }
        }

        return $outdated;
    }

    /**
     * Where a read starts to age: at the first write after it while the read still goes back, or
     * where it ran. A write that came later finds the read already dropped, so it does not bring it
     * back: one write after fifteen questions would otherwise resend every lookup since the last one.
     *
     * @param array<int, int> $usersFrom
     * @param array<int, int|null> $writeFrom
     */
    private function ageFrom(int $readIndex, array $usersFrom, array $writeFrom): int
    {
        $write = $writeFrom[$readIndex + 1];
        $usersBetween = $write === null ? 0 : $usersFrom[$readIndex + 1] - $usersFrom[$write];

        return $write !== null && $usersBetween <= self::READ_TURNS_KEPT ? $write : $readIndex;
    }

    /**
     * @param array<string, mixed> $message
     */
    private function hasWrite(array $message): bool
    {
        $calls = $this->callsOf($message);

        return $calls !== [] && count($this->storedReadIds($message)) < count($calls);
    }

    /**
     * @param array<string, mixed> $message
     * @return list<string>
     */
    private function storedReadIds(array $message): array
    {
        return array_values(array_map(
            static fn (array $call): string => (string)($call['id'] ?? ''),
            array_filter($this->callsOf($message), static fn (array $call): bool => ($call[ChatService::STORED_READ] ?? false) === true)
        ));
    }

    /**
     * @param array<string, mixed> $message
     * @return list<array<string, mixed>>
     */
    private function callsOf(array $message): array
    {
        $calls = $message['tool_calls'] ?? null;
        if (is_string($calls)) {
            $calls = json_decode($calls, true);
        }
        if (($message['role'] ?? '') !== 'assistant' || !is_array($calls)) {
            return [];
        }

        return array_values(array_filter($calls, 'is_array'));
    }
}
