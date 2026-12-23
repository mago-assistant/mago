<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Skill;

/**
 * A validating action whose refusal needs the administrator, such as a lookup the admin may make.
 * Kept apart from ValidatingActionInterface so existing actions need not implement it.
 * @api
 */
interface AdminAwareValidatingActionInterface
{
    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null The tool result to record instead of asking for confirmation, or null
     */
    public function findRefusalFor(array $params, int $adminUserId): ?array;
}
