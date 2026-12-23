<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Tool;

/**
 * A tool that completes a call from what the conversation already settled, before the call is
 * checked, shown for confirmation or run. Kept apart from ToolInterface so existing tools outside
 * this module need not implement it.
 * @api
 */
interface HistoryAwareToolInterface
{
    /**
     * @param array<string, mixed> $input
     * @param array<int, array<string, mixed>> $history
     * @param int $turnStart Index in $history of the message the current turn answers
     * @return array<string, mixed>
     */
    public function withHistory(array $input, array $history, int $turnStart): array;
}
