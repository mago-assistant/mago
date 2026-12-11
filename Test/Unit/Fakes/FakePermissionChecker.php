<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Skills\PermissionChecker;

final class FakePermissionChecker extends PermissionChecker
{
    /** @var array<string, bool> */
    private array $decisions = [];

    private array $explicitGrants = [];

    private ?int $onlyAdminUserId = null;

    /** @var array<string, array<int, string>> skill name => admin user id => permission */
    private array $rows = [];

    public function __construct()
    {
    }

    public function withDecision(string $skillName, string $action, bool $isAllowed): self
    {
        $this->decisions[$skillName . ':' . $action] = $isAllowed;

        return $this;
    }

    public function isAllowed(int $adminUserId, string $skillName, string $action = 'read'): bool
    {
        return $this->decisions[$skillName . ':' . $action] ?? false;
    }

    /**
     * An explicit per-user row, as the real checker reads it from mago_skill_permission; kept apart
     * from withDecision() because isAllowed() also answers yes through the module-wide fallback.
     */
    public function withExplicitGrant(string $skillName, string $action): self
    {
        $this->explicitGrants[$skillName . ':' . $action] = true;

        return $this;
    }

    /**
     * The explicit rows are this admin's: asked for anyone else, or for nobody, there is no row.
     */
    public function onlyForAdmin(int $adminUserId): self
    {
        $this->onlyAdminUserId = $adminUserId;

        return $this;
    }

    public function isExplicitlyAllowed(int $adminUserId, string $skillName, string $action = 'read'): bool
    {
        if ($this->onlyAdminUserId !== null && $adminUserId !== $this->onlyAdminUserId) {
            return false;
        }

        return $this->explicitGrants[$skillName . ':' . $action] ?? false;
    }

    /**
     * A stored row of one admin user, as the Skills screen reads and compares them.
     */
    public function withRow(int $adminUserId, string $skillName, string $permission): self
    {
        $this->rows[$skillName][$adminUserId] = $permission;

        return $this;
    }

    public function isGrantedToAnyone(string $skillName): bool
    {
        return isset($this->explicitGrants[$skillName . ':read'])
            || isset($this->explicitGrants[$skillName . ':write'])
            || array_intersect($this->rows[$skillName] ?? [], ['read', 'write']) !== [];
    }

    public function permissionsFor(string $skillName): array
    {
        return $this->rows[$skillName] ?? [];
    }
}
