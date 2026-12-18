<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Cron;

use MagoAssistant\Mago\Service\DataFile\DataFileRepositoryInterface;

/**
 * Uploaded data files are for the change they were attached for, not an archive: they are deleted
 * after a week. A job that used one keeps its own copy of the values.
 */
class CleanDataFiles
{
    public const RETENTION = '-7 days';

    public function __construct(
        private readonly DataFileRepositoryInterface $dataFiles
    ) {
    }

    public function execute(): void
    {
        $this->dataFiles->deleteOlderThan(new \DateTimeImmutable(self::RETENTION, new \DateTimeZone('UTC')));
    }
}
