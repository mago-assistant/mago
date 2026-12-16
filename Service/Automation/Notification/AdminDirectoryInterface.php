<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Notification;

/**
 * The active admin users an automation may email. Deactivated admins are not found.
 */
interface AdminDirectoryInterface
{
    /**
     * @return array{user_id: string, email: string, firstname: string, lastname: string}|null
     */
    public function activeById(int $adminUserId): ?array;

    /**
     * @param string $email Matched without regard to case
     * @return array{user_id: string, email: string, firstname: string, lastname: string}|null
     */
    public function activeByEmail(string $email): ?array;
}
