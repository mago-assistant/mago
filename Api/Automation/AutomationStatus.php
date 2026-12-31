<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Automation;

enum AutomationStatus: string
{
    case Active = 'active';
    case Paused = 'paused';

    /**
     * The status as the admin reads it, translated
     */
    public function label(): string
    {
        return (string)match ($this) {
            self::Active => __('Active'),
            self::Paused => __('Paused'),
        };
    }
}
