<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Job;

enum JobStatus: string
{
    /** Waits for the moment the admin chose; cron queues it then */
    case Scheduled = 'scheduled';
    case Queued = 'queued';
    case Running = 'running';
    case Paused = 'paused';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function isFinished(): bool
    {
        return in_array($this, [self::Completed, self::Failed, self::Cancelled], true);
    }

    public function canPause(): bool
    {
        return in_array($this, [self::Queued, self::Running], true);
    }

    public function canResume(): bool
    {
        return $this === self::Paused;
    }

    public function canCancel(): bool
    {
        return !$this->isFinished();
    }

    /**
     * The status as the admin reads it, translated
     */
    public function label(): string
    {
        return (string)match ($this) {
            self::Scheduled => __('Scheduled'),
            self::Queued => __('Queued'),
            self::Running => __('Running'),
            self::Paused => __('Paused'),
            self::Completed => __('Completed'),
            self::Failed => __('Failed'),
            self::Cancelled => __('Cancelled'),
        };
    }
}
