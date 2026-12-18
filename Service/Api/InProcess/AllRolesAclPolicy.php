<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Api\InProcess;

use Magento\Framework\Acl\Builder;
use Magento\Framework\Authorization\PolicyInterface;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

/**
 * Permission checks for any admin role in one process. Since Magento 2.4.8 (Mage-OS 1.1) Magento's own
 * policy loads the rules of only the first role it checks and keeps that ACL for the rest of the
 * process, so a second admin checked in the same cron run or queue consumer gets wrong answers. This
 * policy keeps an ACL of its own, built with the rules of every role. It can go once Magento keys its
 * runtime ACL by role (Framework\Authorization\Policy\Acl and Framework\Acl\Builder).
 */
class AllRolesAclPolicy implements PolicyInterface, ResetAfterRequestInterface
{
    /**
     * @param Builder $aclBuilder An instance of its own (a virtual type in di.xml), never Magento's shared one
     */
    public function __construct(
        private readonly Builder $aclBuilder
    ) {
    }

    /**
     * @param string|null $roleId
     * @param string $resourceId
     * @param string|null $privilege
     */
    public function isAllowed($roleId, $resourceId, $privilege = null): bool
    {
        if ($roleId === null || $roleId === '') {
            return false;
        }

        $acl = $this->aclBuilder->getAcl();
        if (!$acl->hasRole($roleId)) {
            return false;
        }

        return $acl->hasResource($resourceId)
            ? $acl->isAllowed($roleId, $resourceId, $privilege)
            : $acl->isAllowed($roleId, null, $privilege);
    }

    /**
     * Roles and rules are read again on the next check, e.g. after an admin's role was changed
     */
    public function _resetState(): void
    {
        $this->aclBuilder->resetRuntimeAcl();
    }
}
