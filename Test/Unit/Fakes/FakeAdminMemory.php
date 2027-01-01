<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Memory\AdminMemory;

/**
 * Memory in an array instead of the database; off and empty until a test says otherwise
 */
final class FakeAdminMemory extends AdminMemory
{
    /** @var array<int, bool> */
    private array $enabled = [];

    /** @var array<int, array<string, int>> */
    private array $values = [];

    public function __construct()
    {
    }

    public function withSaved(int $adminUserId, string $key, int $value, bool $enabled = true): self
    {
        $this->values[$adminUserId][$key] = $value;
        $this->enabled[$adminUserId] = $enabled;

        return $this;
    }

    public function isEnabled(int $adminUserId): bool
    {
        return $this->enabled[$adminUserId] ?? false;
    }

    public function setEnabled(int $adminUserId, bool $enabled): void
    {
        $this->enabled[$adminUserId] = $enabled;
    }

    public function saved(int $adminUserId): array
    {
        return $this->values[$adminUserId] ?? [];
    }

    public function save(int $adminUserId, string $key, mixed $value): int
    {
        return $this->values[$adminUserId][$key] = $this->validate($key, $value);
    }

    public function forget(int $adminUserId, string $key): void
    {
        unset($this->values[$adminUserId][$key]);
    }

    public function clear(int $adminUserId): void
    {
        $this->values[$adminUserId] = [];
    }
}
