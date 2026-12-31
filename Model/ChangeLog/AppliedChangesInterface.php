<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\ChangeLog;

interface AppliedChangesInterface
{
    /**
     * The last saved change of every item of the job, in the order they were saved
     *
     * @return list<AppliedChange>
     */
    public function forJob(int $jobId): array;
}
