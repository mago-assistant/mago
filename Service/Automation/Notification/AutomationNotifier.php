<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Notification;

use Magento\Backend\Model\UrlInterface;
use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Api\Automation\RunResult;
use MagoAssistant\Mago\Api\Automation\RunStatus;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;

/**
 * Tells the recipients of an automation what a run found. An answer from a conversation carries
 * privacy tokens: an admin whose role may see customers gets the real values in the email, everyone
 * else reads "[hidden]". The admin inbox only gets the run's summary, which never holds customer data,
 * and only for a problem (unless nobody gets an email), so a watch that reports often does not flood it.
 * One recipient that cannot be reached does not stop the others.
 */
class AutomationNotifier
{
    public const HIDDEN = AnswerHtml::HIDDEN;

    public function __construct(
        private readonly RecipientResolverInterface $recipientResolver,
        private readonly ChannelInterface $channel,
        private readonly AnswerHtml $answerHtml,
        private readonly PrivacyService $privacyService,
        private readonly UrlInterface $backendUrl,
        private readonly ErrorReporter $errorReporter
    ) {
    }

    public function notify(Automation $automation, RunResult $result): Notified
    {
        if (!$result->hasMessage()) {
            return new Notified();
        }

        $url = $this->url('mago/automations/view', $automation->id);
        $jobUrl = $result->jobId !== null && $result->status === RunStatus::WaitingForApproval ? $this->url('mago/jobs/view', $result->jobId) : '';
        if ($result->conversationId !== null) {
            $this->privacyService->beginConversation($result->conversationId);
        }

        $emailed = [];
        $recipients = $this->recipientResolver->emailRecipients($automation);
        foreach ($recipients as $recipient) {
            $isSent = $this->deliver(fn () => $this->channel->email(
                $recipient,
                (string)$result->subject,
                $this->answerHtml->forReader((string)$result->message, $recipient->maySeeCustomerData),
                $url,
                $jobUrl,
                $this->followUpUrl($automation, $recipient, $result)
            ));
            if ($isSent) {
                $emailed[] = $recipient->name;
            }
        }
        $isProblem = in_array($result->status, [RunStatus::NeedsAttention, RunStatus::WaitingForApproval, RunStatus::Failed], true);
        $isInInbox = $automation->recipients->isUsingInbox && ($isProblem || $recipients === [])
            && $this->deliver(fn () => $this->channel->inbox((string)$result->subject, $result->summary, $jobUrl ?: $url, $isProblem));

        return new Notified($emailed, $isInInbox);
    }

    /**
     * Only the owner can open the run's conversation: it is theirs, the chat shows nobody else's
     */
    private function followUpUrl(Automation $automation, Recipient $recipient, RunResult $result): string
    {
        if ($result->conversationId === null || !FollowUp::canAsk($automation, (int)$recipient->adminUserId)) {
            return '';
        }

        return $this->backendUrl->getUrl('mago/automations/view', [
            'id' => $automation->id,
            FollowUp::PARAM => $result->conversationId,
            '_nosecret' => true,
        ]);
    }

    private function deliver(callable $send): bool
    {
        try {
            $send();

            return true;
        } catch (\Throwable $exception) {
            $this->errorReporter->log('AutomationNotifier', $exception);

            return false;
        }
    }

    /**
     * A link that works in any admin session: an email or inbox notice is opened long after, and
     * in another session than the one that made it, so it carries no secret key
     */
    private function url(string $route, int $id): string
    {
        return $this->backendUrl->getUrl($route, ['id' => $id, '_nosecret' => true]);
    }
}
