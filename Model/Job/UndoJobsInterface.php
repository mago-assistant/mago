<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Job;

interface UndoJobsInterface
{
    /**
     * The undo job of this job that has not finished yet, if there is one
     */
    public function openUndoJobOf(int $jobId): ?int;
}
