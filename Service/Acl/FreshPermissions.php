<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Acl;

use Magento\Framework\Acl\Builder;
use MagoAssistant\Mago\Service\Api\InProcess\AdminAuthorizationFactory;
use MagoAssistant\Mago\Service\Api\InProcess\AllRolesAclPolicy;

/**
 * Forget the permissions a long-lived process remembered: which admins are active, their roles, and
 * Magento's ACL rules. The queue consumer runs for minutes; without this, an admin who was
 * deactivated or lost a role meanwhile would keep their old rights until the process restarts.
 */
class FreshPermissions implements PermissionCacheInterface
{
    public function __construct(
        private readonly AdminAuthorizationFactory $adminAuthorizationFactory,
        private readonly Builder $aclBuilder,
        private readonly AllRolesAclPolicy $allRolesAclPolicy
    ) {
    }

    public function forget(): void
    {
        $this->adminAuthorizationFactory->_resetState();
        $this->aclBuilder->resetRuntimeAcl();
        $this->allRolesAclPolicy->_resetState();
    }
}
