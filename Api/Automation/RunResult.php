<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Automation;

/**
 * What one run of an automation did, and what to tell the recipients. A run without a message
 * notifies nobody: a check that found nothing new stays quiet.
 *
 * The message is Markdown. When it comes from a conversation it may hold privacy tokens, which are
 * replaced by the real values only for recipients allowed to see them.
 */
final class RunResult
{
    /**
     * @param array<string, mixed>|null $state What this run saw, kept for the next run; null keeps the old state
     * @param bool $shouldPause The automation stops until an admin resumes it, e.g. because the run
     *             would change more than an unattended run may
     */
    public function __construct(
        public readonly RunStatus $status,
        public readonly string $summary,
        public readonly ?string $subject = null,
        public readonly ?string $message = null,
        public readonly ?int $conversationId = null,
        public readonly ?int $jobId = null,
        public readonly ?array $state = null,
        public readonly bool $shouldPause = false
    ) {
    }

    public function hasMessage(): bool
    {
        return $this->subject !== null && $this->message !== null && trim($this->message) !== '';
    }
}
