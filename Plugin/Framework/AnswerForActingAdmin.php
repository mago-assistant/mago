<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Plugin\Framework;

use Magento\Framework\Authorization;
use MagoAssistant\Mago\Service\Api\InProcess\AccessDeniedException;
use MagoAssistant\Mago\Service\Api\InProcess\AdminAuthorizationFactory;
use MagoAssistant\Mago\Service\Acl\ActingAdmin;

/**
 * Magento's permission check for background work. Cron and the queue consumer have no admin session,
 * so while a job or automation runs as an admin, Magento's Authorization answers with that admin's ACL.
 * Outside that work, which is every normal request, Magento's own check runs unchanged. An admin that
 * is disabled or deleted is allowed nothing.
 */
class AnswerForActingAdmin
{
    public function __construct(
        private readonly ActingAdmin $actingAdmin,
        private readonly AdminAuthorizationFactory $adminAuthorizationFactory
    ) {
    }

    /**
     * @param string $resource
     * @param string|null $privilege
     */
    public function aroundIsAllowed(Authorization $subject, callable $proceed, $resource, $privilege = null): bool
    {
        $adminUserId = $this->actingAdmin->adminUserId();
        if ($adminUserId === null) {
            return (bool)$proceed($resource, $privilege);
        }

        try {
            return $this->adminAuthorizationFactory->create($adminUserId)->isAllowed($resource, $privilege);
        } catch (AccessDeniedException) {
            return false;
        }
    }
}
