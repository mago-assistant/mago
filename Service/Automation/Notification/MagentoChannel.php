<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Notification;

use Magento\Framework\App\Area;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Store\Model\Store;
use MagoAssistant\Mago\Model\Config\AutomationsConfig;

/**
 * Email through Magento's own mail setup and template system, with the sender identity from the
 * configuration; inbox notices through Magento's admin notifications.
 */
class MagentoChannel implements ChannelInterface
{
    public const EMAIL_TEMPLATE = 'mago_automation_notification';

    public function __construct(
        private readonly TransportBuilder $transportBuilder,
        private readonly NotifierInterface $notifier,
        private readonly AutomationsConfig $config
    ) {
    }

    public function email(Recipient $recipient, string $subject, string $html, string $automationUrl, string $jobUrl, string $followUpUrl = ''): void
    {
        $this->transportBuilder
            ->setTemplateIdentifier(self::EMAIL_TEMPLATE)
            ->setTemplateOptions(['area' => Area::AREA_ADMINHTML, 'store' => Store::DEFAULT_STORE_ID])
            ->setTemplateVars([
                'subject' => $subject,
                'body_html' => $html,
                'automation_url' => $automationUrl,
                'job_url' => $jobUrl,
                'follow_up_url' => $followUpUrl,
                'recipient_name' => $recipient->name,
            ])
            ->setFromByScope($this->config->emailIdentity())
            ->addTo($recipient->email, $recipient->name)
            ->getTransport()
            ->sendMessage();
    }

    public function inbox(string $subject, string $summary, string $automationUrl, bool $isProblem): void
    {
        if ($isProblem) {
            $this->notifier->addMajor($subject, $summary, $automationUrl);

            return;
        }

        $this->notifier->addNotice($subject, $summary, $automationUrl);
    }
}
