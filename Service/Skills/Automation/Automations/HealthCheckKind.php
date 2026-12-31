<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Automation\Automations;

use MagoAssistant\Mago\Service\Automation\Handler\HealthCheck;
use MagoAssistant\Mago\Service\Automation\Handler\HealthCheckHandler;

class HealthCheckKind implements AutomationKindInterface
{
    public function getType(): string
    {
        return HealthCheckHandler::TYPE;
    }

    public function getActionName(): string
    {
        return 'create_health_check';
    }

    public function getDescription(): string
    {
        return 'Keep an eye on things inside Magento that should keep happening: a cron job (e.g. an integration\'s sync) '
            . 'that must keep succeeding, or orders, reviews or customer accounts that must keep coming in';
    }

    public function getParameterSchema(): array
    {
        return [
            'checks' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'type' => ['type' => 'string', 'enum' => [HealthCheck::CRON_JOB, HealthCheck::NEW_RECORDS]],
                        'job_code' => ['type' => 'string', 'description' => 'For cron_job: the job code, from cron_status'],
                        'records' => ['type' => 'string', 'enum' => array_keys(HealthCheck::RECORDS), 'description' => 'For new_records'],
                        'max_hours' => ['type' => 'integer', 'description' => 'How many hours without success or new records is a problem'],
                    ],
                ],
            ],
        ];
    }

    public function getSafetyLine(int $maxChangesPerRun, array $params): string
    {
        return 'It only reads data and never changes anything. It tells you when a check starts failing and when it is '
            . 'back to normal, and stays quiet in between. Services outside Magento are not checked.';
    }
}
