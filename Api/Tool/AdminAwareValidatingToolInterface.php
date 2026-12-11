<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Tool;

/**
 * A tool that can refuse a proposed write before the confirmation prompt with the administrator at
 * hand, so the refusal may include what needs a lookup. Used instead of ValidatingToolInterface where
 * the admin is known. Kept apart from ToolInterface so existing tools need not implement it.
 * @api
 */
interface AdminAwareValidatingToolInterface
{
    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null The tool result to record instead of asking for confirmation, or null
     */
    public function findRefusalFor(array $input, int $adminUserId): ?array;
}
