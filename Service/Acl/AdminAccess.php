<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Acl;

use MagoAssistant\Mago\Service\Api\InProcess\AccessDeniedException;
use MagoAssistant\Mago\Service\Api\InProcess\AdminAuthorizationFactory;

/**
 * Whether a given admin, not the one in the session, is active and holds a set of permissions.
 * Background work asks this for the admin it runs as.
 */
class AdminAccess
{
    public function __construct(
        private readonly AdminAuthorizationFactory $adminAuthorizationFactory
    ) {
    }

    /**
     * @param list<string> $resources
     */
    public function denialReason(int $adminUserId, array $resources): ?string
    {
        try {
            $authorization = $this->adminAuthorizationFactory->create($adminUserId);
        } catch (AccessDeniedException) {
            return (string)__('The admin user it runs as is no longer active.');
        }

        $missing = array_values(array_filter(
            $resources,
            static fn (string $resource): bool => !$authorization->isAllowed($resource)
        ));

        return $missing === []
            ? null
            : (string)__('The admin user it runs as no longer has the permission it needs (%1).', implode(', ', $missing));
    }

    public function isAllowed(int $adminUserId, string $resource): bool
    {
        return $this->denialReason($adminUserId, [$resource]) === null;
    }
}
