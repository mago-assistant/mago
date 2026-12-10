<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Theme;

/**
 * The accent-derived `--mago-*` custom properties: the configured accent plus the tint, hover
 * colour and RGB triplet computed from it.
 */
class AccentTokens
{
    /**
     * @param string $accentColor #RRGGBB, validated by the config repository
     * @param string $textColor #RRGGBB, validated by the config repository
     * @return array<string, string> custom property name (with leading dashes) => value
     */
    public function derive(string $accentColor, string $textColor): array
    {
        $hex = ltrim($accentColor, '#');
        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));

        // Tint: the accent at ~15% over white. Carries the user's own messages and the
        // "working" pill, so the panel stays light whatever accent is configured.
        $light = sprintf(
            '#%02x%02x%02x',
            (int)(255 - (255 - $r) * 0.15),
            (int)(255 - (255 - $g) * 0.15),
            (int)(255 - (255 - $b) * 0.15)
        );

        // Hover: lighten dark colors, darken light colors
        $luminance = 0.2126 * ($r / 255) + 0.7152 * ($g / 255) + 0.0722 * ($b / 255);
        if ($luminance < 0.3) {
            $hover = sprintf(
                '#%02x%02x%02x',
                min(255, (int)($r + (255 - $r) * 0.25)),
                min(255, (int)($g + (255 - $g) * 0.25)),
                min(255, (int)($b + (255 - $b) * 0.25))
            );
        } else {
            $hover = sprintf('#%02x%02x%02x', (int)($r * 0.8), (int)($g * 0.8), (int)($b * 0.8));
        }

        return [
            '--mago-accent' => $accentColor,
            '--mago-accent-hover' => $hover,
            '--mago-accent-light' => $light,
            '--mago-accent-rgb' => "$r,$g,$b",
            '--mago-accent-text' => $textColor,
        ];
    }
}
