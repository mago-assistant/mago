<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Api\InProcess;

use Magento\Framework\Authorization\PolicyInterface;
use Magento\Framework\AuthorizationInterface;

/**
 * The ACL of one admin role. Not Magento's own Authorization class, so plugins on that class (such as
 * the one answering for the admin a background job runs as) never change whom this one answers for.
 */
final class AdminAuthorization implements AuthorizationInterface
{
    public function __construct(
        private readonly PolicyInterface $policy,
        private readonly ?string $aclRoleId
    ) {
    }

    /**
     * @param string $resource
     * @param string|null $privilege
     */
    public function isAllowed($resource, $privilege = null): bool
    {
        return $this->aclRoleId !== null && $this->policy->isAllowed($this->aclRoleId, $resource, $privilege);
    }
}
