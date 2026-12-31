<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use Magento\Framework\Authorization\RoleLocatorInterface;

final class FakeRoleLocator implements RoleLocatorInterface
{
    public function __construct(
        private readonly ?string $aclRoleId
    ) {
    }

    public function getAclRoleId(): ?string
    {
        return $this->aclRoleId;
    }
}
