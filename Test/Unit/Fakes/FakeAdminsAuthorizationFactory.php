<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use Magento\Framework\AuthorizationInterface;
use MagoAssistant\Mago\Service\Api\InProcess\AccessDeniedException;
use MagoAssistant\Mago\Service\Api\InProcess\AdminAuthorizationFactory;

/**
 * Each active admin user has their own ACL resources; an admin that is not listed is inactive and
 * refused, as the real factory refuses a disabled or deleted admin. Permissions can be taken away
 * halfway through a test.
 */
final class FakeAdminsAuthorizationFactory extends AdminAuthorizationFactory
{
    /**
     * @param array<int, list<string>> $resourcesByAdmin
     */
    public function __construct(
        private array $resourcesByAdmin
    ) {
    }

    public function create(int $adminUserId): AuthorizationInterface
    {
        if (!isset($this->resourcesByAdmin[$adminUserId])) {
            throw new AccessDeniedException(__('The admin user is not active.'));
        }

        return new FakeAclAuthorization($this->resourcesByAdmin[$adminUserId]);
    }

    /**
     * @param list<string> $resources
     */
    public function givenAdminHolds(int $adminUserId, array $resources): void
    {
        $this->resourcesByAdmin[$adminUserId] = $resources;
    }

    public function givenAdminIsDeactivated(int $adminUserId): void
    {
        unset($this->resourcesByAdmin[$adminUserId]);
    }
}
