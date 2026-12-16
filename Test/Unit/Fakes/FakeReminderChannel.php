<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Automation\Notification\Recipient;
use MagoAssistant\Mago\Service\Job\Reminder\ReminderChannelInterface;

final class FakeReminderChannel implements ReminderChannelInterface
{
    /** @var list<array{to: string, subject: string, html: string}> */
    private array $emails = [];

    /** @var list<array{subject: string, summary: string}> */
    private array $notices = [];

    private bool $isUnreachable = false;

    public function givenUnreachable(): self
    {
        $this->isUnreachable = true;

        return $this;
    }

    public function givenReachableAgain(): self
    {
        $this->isUnreachable = false;

        return $this;
    }

    public function email(Recipient $recipient, string $subject, string $html, string $jobUrl): void
    {
        $this->failWhenUnreachable();
        $this->emails[] = ['to' => $recipient->email, 'subject' => $subject, 'html' => $html];
    }

    public function inbox(string $subject, string $summary, string $jobUrl): void
    {
        $this->failWhenUnreachable();
        $this->notices[] = ['subject' => $subject, 'summary' => $summary];
    }

    private function failWhenUnreachable(): void
    {
        if ($this->isUnreachable) {
            throw new \RuntimeException('Connection refused');
        }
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
