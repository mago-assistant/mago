<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Job;

/**
 * The result of processing one job item, as the handler reports it. The changes carry the old and
 * new value of every field the handler wrote; they are what the change log keeps.
 */
final class ItemOutcome
{
    /**
     * @param list<FieldChange> $changes
     */
    private function __construct(
        public readonly ItemStatus $status,
        public readonly string $message,
        public readonly array $changes,
        public readonly ?int $storeId,
        public readonly int $aiTokens = 0
    ) {
    }

    /**
     * The same outcome, with the AI tokens it took to reach it
     */
    public function withAiTokens(int $aiTokens): self
    {
        return new self($this->status, $this->message, $this->changes, $this->storeId, $aiTokens);
    }

    /**
     * A change that is ready but waits for the admin's approval before it is written
     *
     * @param list<FieldChange> $changes
     */
    public static function proposed(array $changes, ?int $storeId = null): self
    {
        return new self(ItemStatus::Proposed, '', $changes, $storeId);
    }

    /**
     * @param list<FieldChange> $changes
     */
    public static function applied(array $changes, ?int $storeId = null, string $message = ''): self
    {
        return new self(ItemStatus::Applied, $message, $changes, $storeId);
    }

    /**
     * @param list<FieldChange> $notSaved What would have been written, shown so the admin can judge it
     */
    public static function failed(string $message, array $notSaved = []): self
    {
        return new self(ItemStatus::Failed, $message, $notSaved, null);
    }

    public static function skipped(string $message): self
    {
        return new self(ItemStatus::Skipped, $message, [], null);
    }

    public static function unverified(string $message): self
    {
        return new self(ItemStatus::Unverified, $message, [], null);
    }

    public static function notStarted(string $message): self
    {
        return new self(ItemStatus::NotStarted, $message, [], null);
    }
}
