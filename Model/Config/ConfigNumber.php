<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Config;

/**
 * A number setting that must be positive, such as a limit. An empty or invalid value falls back to
 * the default.
 */
final class ConfigNumber
{
    public static function positive(mixed $value, int $default): int
    {
        return is_numeric($value) && (int)$value > 0 ? (int)$value : $default;
    }
}
