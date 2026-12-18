<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job\Reminder;

use Magento\Framework\App\Area;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Store\Model\Store;
use MagoAssistant\Mago\Model\Config\AutomationsConfig;
use MagoAssistant\Mago\Service\Automation\Notification\Recipient;

/**
 * Sends reminders with Magento's mailer and the admin inbox, from the sender set for automations
 */
class MagentoReminderChannel implements ReminderChannelInterface
{
    public const EMAIL_TEMPLATE = 'mago_job_reminder';

    public function __construct(
        private readonly TransportBuilder $transportBuilder,
        private readonly NotifierInterface $notifier,
        private readonly AutomationsConfig $config
    ) {
    }

    public function email(Recipient $recipient, string $subject, string $html, string $jobUrl): void
    {
        $this->transportBuilder
            ->setTemplateIdentifier(self::EMAIL_TEMPLATE)
            ->setTemplateOptions(['area' => Area::AREA_ADMINHTML, 'store' => Store::DEFAULT_STORE_ID])
            ->setTemplateVars([
                'subject' => $subject,
                'body_html' => $html,
                'job_url' => $jobUrl,
                'recipient_name' => $recipient->name,
            ])
            ->setFromByScope($this->config->emailIdentity())
            ->addTo($recipient->email, $recipient->name)
            ->getTransport()
            ->sendMessage();
    }

    public function inbox(string $subject, string $summary, string $jobUrl): void
    {
        $this->notifier->addNotice($subject, $summary, $jobUrl);
    }
}
