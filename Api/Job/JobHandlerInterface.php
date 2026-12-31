<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Job;

/**
 * Does the work of one job type, one item at a time. Register a handler under its job type in the
 * handlers argument of MagoAssistant\Mago\Service\Job\JobHandlerPool.
 *
 * processItem() runs as the job's admin: every Magento permission check inside it answers for that
 * admin. Read the current value before writing, so the change log keeps it, and report a failure as
 * ItemOutcome::failed() rather than throwing. An exception is recorded as a failure too.
 *
 * @api
 */
interface JobHandlerInterface
{
    /**
     * The Magento ACL resources the job's admin must still hold. Checked before every batch; when one
     * is missing the job pauses instead of running.
     *
     * @return list<string>
     */
    public function getRequiredAclResources(Job $job): array;

    public function processItem(Job $job, JobItem $item): ItemOutcome;
}
