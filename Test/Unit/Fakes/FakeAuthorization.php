<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use Magento\Framework\AuthorizationInterface;

final class FakeAuthorization implements AuthorizationInterface
{
    /**
     * @param list<string> $deniedResources Everything else is allowed
     */
    public function __construct(
        private readonly array $deniedResources = []
    ) {
    }

    public function isAllowed($resource, $privilege = null): bool
    {
        return !in_array($resource, $this->deniedResources, true);
    }
}
