<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Block\Adminhtml\Job;

/**
 * The options of job-action.js for one button: where it posts, what, and the confirmation with
 * buttons that say what they do
 */
final class JobActionButton
{
    private const JSON_FLAGS = JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP;

    /** Buttons with data-mago-job-action are handled by the page's delegated click handler */
    public const DATA_ATTRIBUTE = 'mago-job-action';

    /**
     * @param array<string, int|string|null> $data
     * @return array{action: string, data: array<string, int|string|null>, confirm: ?array{title: string, message: string, ok: string, cancel: string}}
     */
    public static function options(string $action, array $data, ?string $title = null, string $message = '', string $ok = '', string $cancel = ''): array
    {
        return [
            'action' => $action,
            'data' => $data,
            'confirm' => $title === null ? null : ['title' => $title, 'message' => $message, 'ok' => $ok, 'cancel' => $cancel],
        ];
    }

    /**
     * The same, sent in the background so the page updates in place instead of reloading
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function inBackground(array $options): array
    {
        return ['ajax' => true] + $options;
    }


    /**
     * @param array<string, mixed> $options
     */
    public static function json(array $options): string
    {
        return (string)json_encode($options, self::JSON_FLAGS);
    }
}
