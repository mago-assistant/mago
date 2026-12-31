<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Notification;

/**
 * Where an automation's message goes out: email to one recipient, and a notice in the admin inbox
 */
interface ChannelInterface
{
    /**
     * @param string $jobUrl The job whose changes wait for the recipient, or an empty string
     */
    /**
     * @param string $followUpUrl Opens the run's conversation in the chat; only for the automation's owner, empty for others
     */
    public function email(Recipient $recipient, string $subject, string $html, string $automationUrl, string $jobUrl, string $followUpUrl = ''): void;

    /**
     * @param string $summary Never holds customer data: everyone with inbox access reads it
     * @param bool $isProblem A problem shows in the admin's message bar; a report is a plain notice
     */
    public function inbox(string $subject, string $summary, string $automationUrl, bool $isProblem): void;
}
