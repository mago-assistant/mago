<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job\Reminder;

use MagoAssistant\Mago\Service\Automation\Notification\Recipient;

/**
 * Where a reminder about changes that wait for approval goes
 */
interface ReminderChannelInterface
{
    public function email(Recipient $recipient, string $subject, string $html, string $jobUrl): void;

    /**
     * @param string $summary Never holds customer data: everyone with inbox access reads it
     */
    public function inbox(string $subject, string $summary, string $jobUrl): void;
}
