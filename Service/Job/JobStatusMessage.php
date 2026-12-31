<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job;

use MagoAssistant\Mago\Api\Job\ItemStatus;

/**
 * The message a finished or waiting job shows, worked out from its item counts so it is right again
 * after an admin rejects a proposal or checks a product
 */
class JobStatusMessage
{
    /**
     * @param array<string, int> $counts item status => number of items
     */
    public function forProposals(array $counts): string
    {
        $proposed = $counts[ItemStatus::Proposed->value] ?? 0;

        return match ($proposed) {
            0 => '',
            1 => (string)__('1 change is ready for your review. Check it below, then Approve or Reject it.'),
            default => (string)__('%1 changes are ready for your review. Approve or reject them one by one below, or click Approve All.', $proposed),
        };
    }

    /**
     * @param array<string, int> $counts item status => number of items
     */
    public function forFinished(array $counts): string
    {
        $failed = $counts[ItemStatus::Failed->value] ?? 0;
        $unverified = $counts[ItemStatus::Unverified->value] ?? 0;

        return implode(' ', array_filter([
            $failed === 0 ? '' : (string)($failed === 1 ? __('1 product could not be changed.', $failed) : __('%1 products could not be changed.', $failed)),
            $unverified === 0 ? '' : (string)($unverified === 1 ? __('1 product needs checking.', $unverified) : __('%1 products need checking.', $unverified)),
        ]));
    }
}
