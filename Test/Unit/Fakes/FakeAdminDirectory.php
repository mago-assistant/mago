<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Automation\Notification\AdminDirectoryInterface;

/**
 * Admin users by id; a deactivated one is in the list but never found
 */
final class FakeAdminDirectory implements AdminDirectoryInterface
{
    /** @var array<int, array{user_id: string, email: string, firstname: string, lastname: string, active: bool}> */
    private array $admins = [];

    public function withAdmin(int $userId, string $email, string $name, bool $isActive = true): self
    {
        [$firstname, $lastname] = array_pad(explode(' ', $name, 2), 2, '');
        $this->admins[$userId] = ['user_id' => (string)$userId, 'email' => $email, 'firstname' => $firstname, 'lastname' => $lastname, 'active' => $isActive];

        return $this;
    }

    public function activeById(int $adminUserId): ?array
    {
        $admin = $this->admins[$adminUserId] ?? null;

        return $admin !== null && $admin['active'] ? $this->row($admin) : null;
    }

    public function activeByEmail(string $email): ?array
    {
        foreach ($this->admins as $admin) {
            if ($admin['active'] && strtolower($admin['email']) === strtolower($email)) {
                return $this->row($admin);
            }
        }

        return null;
    }

    /**
     * @param array{user_id: string, email: string, firstname: string, lastname: string, active: bool} $admin
     * @return array{user_id: string, email: string, firstname: string, lastname: string}
     */
    private function row(array $admin): array
    {
        unset($admin['active']);

        return $admin;
    }
}
