<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job\Reminder;

use Magento\Framework\Escaper;
use Magento\Backend\Model\UrlInterface;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Model\Config\JobsConfig;
use MagoAssistant\Mago\Model\Job\JobItemRepositoryInterface;
use MagoAssistant\Mago\Model\Job\WaitingJobsInterface;
use MagoAssistant\Mago\Service\Automation\Notification\AdminDirectoryInterface;
use MagoAssistant\Mago\Service\Automation\Notification\Recipient;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Time\StoreTimezoneInterface;

/**
 * Tells an admin that proposed changes of their jobs still wait: one email when they are still
 * active, and one admin inbox notice, where other admins who may approve see it too. All their
 * waiting jobs go in one message, each with the date its changes expire.
 */
class JobReminder
{
    public function __construct(
        private readonly AdminDirectoryInterface $adminDirectory,
        private readonly ReminderChannelInterface $channel,
        private readonly JobItemRepositoryInterface $items,
        private readonly JobsConfig $config,
        private readonly Escaper $escaper,
        private readonly UrlInterface $backendUrl,
        private readonly ErrorReporter $errorReporter,
        private readonly WaitingJobsInterface $waitingJobs,
        private readonly StoreTimezoneInterface $storeTimezone
    ) {
    }

    /**
     * @param list<Job> $jobs The admin's jobs to remind of
     * @return bool Whether these jobs need no more reminding: it reached someone, or nothing waits
     *              anymore. When nothing could be delivered, the next run tries again.
     */
    public function remind(int $adminUserId, array $jobs): bool
    {
        $waiting = array_values(array_filter(array_map(
            fn (Job $job): ?array => ($proposals = $this->items->countByStatus($job->id)[ItemStatus::Proposed->value] ?? 0) > 0
                ? ['job' => $job, 'proposals' => $proposals]
                : null,
            $jobs
        )));
        if ($waiting === []) {
            return true;
        }

        $subject = count($waiting) === 1
            ? (string)__('"%1" still waits for your approval', $waiting[0]['job']->title)
            : (string)__('%1 jobs still wait for your approval', count($waiting));
        $url = count($waiting) === 1 ? $this->jobUrl($waiting[0]['job']->id) : $this->backendUrl->getUrl('mago/jobs/index', ['_nosecret' => true]);
        $lines = array_map($this->line(...), $waiting);
        $owner = $this->adminDirectory->activeById($adminUserId);
        $isEmailed = $owner !== null && $this->deliver(fn () => $this->channel->email(
            new Recipient($owner['email'], trim($owner['firstname'] . ' ' . $owner['lastname']), true),
            $subject,
            $this->html($waiting, $lines),
            $url
        ));
        $isInInbox = $this->deliver(fn () => $this->channel->inbox($subject, implode(' ', $lines), $url));

        return $isEmailed || $isInInbox;
    }

    /**
     * @param array{job: Job, proposals: int} $waiting
     */
    private function line(array $waiting): string
    {
        $count = $waiting['proposals'] === 1
            ? (string)__('"%1": 1 proposed change waits for your decision.', $waiting['job']->title)
            : (string)__('"%1": %2 proposed changes wait for your decision.', $waiting['job']->title, $waiting['proposals']);
        $expiresAt = $this->expiresAt($waiting['job']->id);

        return $expiresAt === null
            ? $count
            : $count . ' ' . (string)__('If nobody decides by %1, they expire and are not saved.', $this->storeTimezone->format($expiresAt));
    }

    private function expiresAt(int $jobId): ?\DateTimeImmutable
    {
        $days = $this->config->proposalExpiryDays();
        $since = $this->waitingJobs->waitingSince($jobId);

        return $days === 0 || $since === null ? null : $since->modify(sprintf('+%d days', $days));
    }

    /**
     * @param list<array{job: Job, proposals: int}> $waiting
     * @param list<string> $lines
     */
    private function html(array $waiting, array $lines): string
    {
        $items = array_map(
            fn (array $entry, string $line): string => sprintf(
                '<li><a href="%s">%s</a></li>',
                $this->escaper->escapeHtml($this->jobUrl($entry['job']->id)),
                $this->escaper->escapeHtml($line)
            ),
            $waiting,
            $lines
        );

        return '<p>' . $this->escaper->escapeHtml((string)__('Nothing is saved until you approve it.')) . '</p><ul>' . implode('', $items) . '</ul>';
    }

    private function jobUrl(int $jobId): string
    {
        return $this->backendUrl->getUrl('mago/jobs/view', ['id' => $jobId, '_nosecret' => true]);
    }

    private function deliver(callable $send): bool
    {
        try {
            $send();

            return true;
        } catch (\Throwable $exception) {
            $this->errorReporter->log('JobReminder', $exception);

            return false;
        }
    }
}
