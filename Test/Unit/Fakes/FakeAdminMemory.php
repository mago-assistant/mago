<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Memory\AdminMemory;
use MagoAssistant\Mago\Service\Memory\StaleMemoryException;

/**
 * Memory in an array instead of the database, versioned like the real one; off and empty until a test says
 * otherwise
 */
final class FakeAdminMemory extends AdminMemory
{
    /** @var array<int, bool> */
    private array $enabled = [];

    /** @var array<int, array<string, int>> */
    private array $values = [];

    /** @var array<int, int> */
    private array $versions = [];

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

    public function setEnabled(int $adminUserId, bool $enabled, ?int $expectedVersion = null): void
    {
        $this->change($adminUserId, $expectedVersion);
        $this->enabled[$adminUserId] = $enabled;
    }

    public function version(int $adminUserId): int
    {
        return $this->versions[$adminUserId] ?? 0;
    }

    public function saved(int $adminUserId): array
    {
        return $this->values[$adminUserId] ?? [];
    }

    public function save(int $adminUserId, string $key, mixed $value, ?int $expectedVersion = null): int
    {
        $value = $this->validate($key, $value);
        $this->change($adminUserId, $expectedVersion);

        return $this->values[$adminUserId][$key] = $value;
    }

    public function forget(int $adminUserId, string $key, ?int $expectedVersion = null): void
    {
        $this->change($adminUserId, $expectedVersion);
        unset($this->values[$adminUserId][$key]);
    }

    public function clear(int $adminUserId, ?int $expectedVersion = null): void
    {
        $this->change($adminUserId, $expectedVersion);
        $this->values[$adminUserId] = [];
    }

    private function change(int $adminUserId, ?int $expectedVersion): void
    {
        if ($expectedVersion !== null && $expectedVersion !== $this->version($adminUserId)) {
            throw new StaleMemoryException(__('Your memory changed after this was shown.'));
        }
        $this->versions[$adminUserId] = $this->version($adminUserId) + 1;
    }
}
