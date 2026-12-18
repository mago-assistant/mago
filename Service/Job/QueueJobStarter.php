<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job;

use Magento\Framework\MessageQueue\PublisherInterface;
use MagoAssistant\Mago\Service\Error\ErrorReporter;

/**
 * Publishes a message that wakes the Mago jobs consumer, so a job starts within seconds where
 * Magento's queue consumers run. Where they do not, or publishing fails, cron starts the job within
 * a minute; that is why a failure here is logged and not passed on.
 */
class QueueJobStarter implements JobStarterInterface
{
    public const TOPIC = 'mago.jobs.run';

    public function __construct(
        private readonly PublisherInterface $publisher,
        private readonly ErrorReporter $errorReporter
    ) {
    }

    public function start(int $jobId): void
    {
        try {
            $this->publisher->publish(self::TOPIC, (string)$jobId);
        } catch (\Throwable $exception) {
            $this->errorReporter->log('QueueJobStarter', $exception);
        }
    }
}
