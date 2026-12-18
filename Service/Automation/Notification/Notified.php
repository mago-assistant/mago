<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Notification;

/**
 * Who actually heard about one run: the emails that went out and whether the admin inbox got a notice
 */
final class Notified
{
    /**
     * @param list<string> $emailedNames
     */
    public function __construct(
        public readonly array $emailedNames = [],
        public readonly bool $isInInbox = false
    ) {
    }

    public function count(): int
    {
        return count($this->emailedNames) + ($this->isInInbox ? 1 : 0);
    }

    /**
     * "Email to michiel, admin inbox", or an empty string when nobody heard about it
     */
    public function describe(): string
    {
        return implode(', ', array_filter([
            $this->emailedNames === [] ? '' : (string)__('Email to %1', implode(', ', $this->emailedNames)),
            $this->isInInbox ? (string)__('admin inbox') : '',
        ]));
    }
}
