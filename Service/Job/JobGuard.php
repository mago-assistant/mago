<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job;

use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\Job;

/**
 * The checkpoints that stop a running job so an admin can look before it goes on: the test batch is
 * done, the AI budget is spent, or too many items fail. Asked after every item.
 */
class JobGuard
{
    public const MAX_FAILURE_RATIO = 'max_failure_ratio';

    /** The counts when an admin resumed after too many failures; only failures after that count */
    public const ACCEPTED_FAILURES = 'accepted_failures';

    /** Below this many finished items a few failures say little about the rest */
    private const MIN_ITEMS_FOR_FAILURE_RATIO = 10;

    /**
     * @param array<string, int> $counts item status => number of items
     */
    public function stop(Job $job, array $counts): ?JobStop
    {
        $done = self::done($counts);
        $failed = self::failed($counts);
        $hasPendingItems = ($counts[ItemStatus::Pending->value] ?? 0) > 0;
        $hasApprovedItems = ($counts[ItemStatus::Approved->value] ?? 0) > 0;

        return match (true) {
            !$hasPendingItems, $hasApprovedItems => null,
            $this->isFailingTooOften($job, $done, $failed) => new JobStop(
                (string)__(
                    '%1 of the first %2 products failed, more than this job allows, so it stopped. Check the failures below.',
                    $failed,
                    $done
                ) . ' ' . $this->nextStep($counts, (string)__(
                    'Click Resume to do the other %1 anyway, or Cancel Job to stop here.',
                    $counts[ItemStatus::Pending->value] ?? 0
                ))
            ),
            $job->pauseAfterItems !== null && $done >= $job->pauseAfterItems => new JobStop(
                (string)__(
                    'The first %1 products are done. Check the results below. Click Resume to do the other %2, or Cancel Job to stop here.',
                    $done,
                    $counts[ItemStatus::Pending->value] ?? 0
                ),
                true
            ),
            $job->aiTokenBudget !== null && $job->aiTokensUsed >= $job->aiTokenBudget => new JobStop(
                (string)__('The job reached its AI spending limit (%1 tokens).', number_format($job->aiTokenBudget))
                . ' ' . $this->nextStep($counts, (string)__(
                    'Click Resume to allow the same amount again for the other %1 products, or Cancel Job to stop here.',
                    $counts[ItemStatus::Pending->value] ?? 0
                )),
                false,
                true
            ),
            default => null,
        };
    }

    /**
     * What the admin can do now. Changes that wait for approval do not stop Resume: they stay on the
     * page until the admin decides on them.
     *
     * @param array<string, int> $counts
     */
    private function nextStep(array $counts, string $resume): string
    {
        $proposed = $counts[ItemStatus::Proposed->value] ?? 0;
        if ($proposed === 0) {
            return $resume;
        }

        return $resume . ' ' . (string)($proposed === 1
            ? __('The change that waits below stays until you approve or reject it.')
            : __('The %1 changes that wait below stay until you approve or reject them.', $proposed));
    }

    /**
     * @param array<string, int> $counts
     */
    public static function done(array $counts): int
    {
        return array_sum($counts)
            - ($counts[ItemStatus::Pending->value] ?? 0)
            - ($counts[ItemStatus::Approved->value] ?? 0)
            - ($counts[ItemStatus::Running->value] ?? 0);
    }

    /**
     * @param array<string, int> $counts
     */
    public static function failed(array $counts): int
    {
        return ($counts[ItemStatus::Failed->value] ?? 0) + ($counts[ItemStatus::Unverified->value] ?? 0);
    }

    /**
     * Too many failures among the items done since the admin last accepted the failures, if they did
     */
    private function isFailingTooOften(Job $job, int $done, int $failed): bool
    {
        $ratio = $job->definition[self::MAX_FAILURE_RATIO] ?? null;
        $accepted = $job->definition[self::ACCEPTED_FAILURES] ?? [];
        $doneSince = $done - (int)($accepted['done'] ?? 0);
        $failedSince = $failed - (int)($accepted['failed'] ?? 0);

        return is_numeric($ratio) && $doneSince >= self::MIN_ITEMS_FOR_FAILURE_RATIO && $failedSince / $doneSince > (float)$ratio;
    }
}
