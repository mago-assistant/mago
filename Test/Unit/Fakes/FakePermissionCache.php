<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Acl\PermissionCacheInterface;

/**
 * Counts how often the remembered permissions were forgotten
 */
final class FakePermissionCache implements PermissionCacheInterface
{
    private int $forgotten = 0;

    public function forget(): void
    {
        $this->forgotten++;
    }

    public function timesForgotten(): int
    {
        return $this->forgotten;
    }
}
