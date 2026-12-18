<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Automation\Notification\ChannelInterface;
use MagoAssistant\Mago\Service\Automation\Notification\Recipient;

/**
 * Records what would have been sent. One address can be made unreachable.
 */
final class FakeChannel implements ChannelInterface
{
    /** @var list<array{to: string, subject: string, html: string}> */
    private array $emails = [];

    /** @var list<array{subject: string, summary: string, isProblem?: bool}> */
    private array $notices = [];

    private string $unreachable = '';

    /** @var array<string, string> */
    private array $followUpUrls = [];

    public function givenUnreachable(string $email): self
    {
        $this->unreachable = $email;

        return $this;
    }

    public function email(Recipient $recipient, string $subject, string $html, string $automationUrl, string $jobUrl, string $followUpUrl = ''): void
    {
        if ($recipient->email === $this->unreachable) {
            throw new \RuntimeException('Connection refused');
        }
        $this->emails[] = ['to' => $recipient->email, 'subject' => $subject, 'html' => $html];
        $this->followUpUrls[$recipient->email] = $followUpUrl;
    }

    /**
     * The "Ask Mago about this" link each recipient got; empty when they got none
     */
    public function followUpUrlFor(string $email): ?string
    {
        return $this->followUpUrls[$email] ?? null;
    }

    public function inbox(string $subject, string $summary, string $automationUrl, bool $isProblem): void
    {
        $this->notices[] = $isProblem
            ? ['subject' => $subject, 'summary' => $summary, 'isProblem' => true]
            : ['subject' => $subject, 'summary' => $summary];
    }

    /**
     * @return list<array{to: string, subject: string, html: string}>
     */
    public function emails(): array
    {
        return $this->emails;
    }

    /**
     * @return list<array{subject: string, summary: string}>
     */
    public function notices(): array
    {
        return $this->notices;
    }
}
