<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job;

use MagoAssistant\Mago\Api\Job\Job;

/**
 * The lines that described the job on the card the admin approved, kept in its definition
 */
class JobSummary
{
    public const KEY = 'summary';

    /**
     * @return list<string>
     */
    public function lines(Job $job): array
    {
        $lines = $job->definition[self::KEY] ?? [];

        return is_array($lines) ? array_values(array_filter($lines, 'is_string')) : [];
    }
}
