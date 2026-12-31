<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use Magento\Framework\Acl;
use Magento\Framework\Acl\Builder;

/**
 * An ACL builder that builds from the roles given to it, and builds again after a reset
 */
final class FakeAclBuilder extends Builder
{
    /** A role holding this may use everything, like Magento_Backend::all */
    public const ALL = '*';

    private int $builds = 0;

    /**
     * @param array<string, list<string>> $resourcesByRoleId
     * @param list<string> $knownResources
     */
    public function __construct(
        private array $resourcesByRoleId,
        private readonly array $knownResources
    ) {
    }

    public function getAcl(): Acl
    {
        if ($this->_acl instanceof Acl) {
            return $this->_acl;
        }

        $this->builds++;
        $acl = new Acl();
        array_map(static fn (string $resource) => $acl->addResource($resource), $this->knownResources);
        foreach ($this->resourcesByRoleId as $roleId => $resources) {
            $acl->addRole((string)$roleId);
            array_map(static fn (string $resource) => $acl->allow((string)$roleId, $resource === self::ALL ? null : $resource), $resources);
        }

        return $this->_acl = $acl;
    }

    /**
     * @param list<string> $resources
     */
    public function givenRoleHolds(string $roleId, array $resources): void
    {
        $this->resourcesByRoleId[$roleId] = $resources;
    }

    public function builds(): int
    {
        return $this->builds;
    }
}
