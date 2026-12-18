<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Automation;

/**
 * How a run of an automation ended. NothingToDo is a good outcome: the check found nothing. A run
 * that needs attention hit a problem an admin should look at. A run waiting for approval worked as
 * designed and handed its changes to a job an admin approves.
 */
enum RunStatus: string
{
    case Running = 'running';
    case Succeeded = 'succeeded';
    case NothingToDo = 'nothing_to_do';
    case NeedsAttention = 'needs_attention';
    /** A problem that was reported before and is not solved yet: shown as a warning, not reported again */
    case StillFailing = 'still_failing';
    case WaitingForApproval = 'waiting_for_approval';
    case Failed = 'failed';

    /**
     * The status as the admin reads it, translated
     */
    public function label(): string
    {
        return (string)match ($this) {
            self::Running => __('Running'),
            self::Succeeded => __('Succeeded'),
            self::NothingToDo => __('Nothing to do'),
            self::NeedsAttention => __('Needs attention'),
            self::StillFailing => __('Still failing'),
            self::WaitingForApproval => __('Waiting for approval'),
            self::Failed => __('Failed'),
        };
    }
}
