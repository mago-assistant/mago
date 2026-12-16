<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Config;

/**
 * The two kinds of number setting Mago has: a limit that must be positive, and a period or limit
 * where 0 switches the feature off. An empty or invalid value falls back to the default.
 */
final class ConfigNumber
{
    public static function positive(mixed $value, int $default): int
    {
        return is_numeric($value) && (int)$value > 0 ? (int)$value : $default;
    }

    public static function zeroMeansOff(mixed $value, int $default): int
    {
        return is_numeric($value) ? max(0, (int)$value) : $default;
    }
}
