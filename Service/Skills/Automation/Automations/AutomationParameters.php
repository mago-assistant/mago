<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Automation\Automations;

use MagoAssistant\Mago\Api\Automation\Schedule;

/**
 * The parameters every kind of automation shares: its name, when it runs and who hears about it
 */
final class AutomationParameters
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function common(): array
    {
        return [
            'name' => ['type' => 'string', 'description' => 'Short name the admin recognises, e.g. "Monday revenue overview"'],
            'schedule' => [
                'type' => 'object',
                'description' => 'When it runs, in the store timezone.',
                'properties' => [
                    'frequency' => ['type' => 'string', 'enum' => [Schedule::EVERY_MINUTES, Schedule::HOURLY, Schedule::DAILY, Schedule::WEEKLY]],
                    'time' => ['type' => 'string', 'description' => 'HH:MM, for daily and weekly; for hourly only the minutes count'],
                    'weekday' => ['type' => 'integer', 'description' => '1 = Monday ... 7 = Sunday, for weekly'],
                    'interval_minutes' => ['type' => 'integer', 'description' => 'For every_minutes, at least ' . Schedule::MIN_INTERVAL_MINUTES],
                ],
            ],
            'recipients' => [
                'type' => 'object',
                'description' => 'Who hears about a run. By default the admin by email and the admin inbox.',
                'properties' => [
                    'email_owner' => ['type' => 'boolean'],
                    'emails' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Extra email addresses'],
                    'admin_inbox' => ['type' => 'boolean'],
                ],
            ],
        ];
    }
}
