<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Job;

/**
 * What happened to one item of a job. Running is only seen while the item is being processed: an
 * item still running when a new run starts was interrupted, its outcome is unknown and it becomes
 * Unverified. It is never retried automatically. Items a cancelled job never reached are NotStarted.
 * A Proposed item has a change ready that is only written once an admin approves it. An admin marks
 * an Unverified item Checked once they looked at the product, and a Proposed one Rejected when its
 * change should not be written. An Approved item has a proposal an admin approved: it is saved
 * before any other work of the job, and needs no AI.
 */
enum ItemStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Applied = 'applied';
    case Failed = 'failed';
    case Skipped = 'skipped';
    case Unverified = 'unverified';
    case NotStarted = 'not_started';
    case Proposed = 'proposed';
    case Checked = 'checked';
    case Rejected = 'rejected';
    case Approved = 'approved';
    case Expired = 'expired';

    /**
     * Whether the item's change ended up on the entity
     */
    public function isWritten(): bool
    {
        return $this === self::Applied;
    }

    /**
     * Whether the item is done with, in whatever way; not started and waiting items are not
     */
    public function isProcessed(): bool
    {
        return !in_array($this, [self::Pending, self::Approved, self::Running, self::NotStarted], true);
    }

    /**
     * The status as the admin reads it, translated
     */
    public function label(): string
    {
        return (string)match ($this) {
            self::Pending => __('Pending'),
            self::Running => __('Running'),
            self::Applied => __('Saved'),
            self::Failed => __('Failed'),
            self::Skipped => __('Skipped'),
            self::Unverified => __('Needs checking'),
            self::NotStarted => __('Not started'),
            self::Proposed => __('Waiting for approval'),
            self::Checked => __('Checked'),
            self::Rejected => __('Rejected'),
            self::Approved => __('Approved, saving'),
            self::Expired => __('Expired'),
        };
    }
}
