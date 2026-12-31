<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\ChangeLog;

use MagoAssistant\Mago\Api\Job\ItemOutcome;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\JobItem;

/**
 * The record of what Mago changed in the store, who approved it and the value before and after.
 * It outlives the conversation and the job the change came from.
 */
interface ChangeLogInterface
{
    public function recordJobItem(Job $job, JobItem $item, ItemOutcome $outcome): void;
}
