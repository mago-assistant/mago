<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;

class PermissionChecker
{
    /** @var array<int, array<string, string>> */
    private array $permissionsByUser = [];

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    public function isAllowed(int $adminUserId, string $skillName, string $action = 'read'): bool
    {
        $permission = $this->getPermission($adminUserId, $skillName);

        if ($permission !== null) {
            return match ($permission) {
                'write' => true,
                'read' => $action === 'read',
                default => false,
            };
        }

        // Fallback to standard ACL
        if ($action === 'write') {
            return $this->authorization->isAllowed('MagoAssistant_Mago::assistant_write');
        }
        return $this->authorization->isAllowed('MagoAssistant_Mago::assistant_read');
    }

    /**
     * Whether an explicit per-user grant covers this call, without the fallback to the module-wide
     * assistant_read/assistant_write resources that isAllowed() applies. This is the gate for a tool
     * declaring Acl::MAGO_PER_USER: holding the assistant at all is not the same as having been
     * given that tool, so without a row of its own the answer is no.
     */
    public function isExplicitlyAllowed(int $adminUserId, string $skillName, string $action = 'read'): bool
    {
        return match ($this->getPermission($adminUserId, $skillName)) {
            'write' => true,
            'read' => $action === 'read',
            default => false,
        };
    }

    /**
     * Whether an active admin holds a read or write row for the skill. A tool that is off until
     * granted (OptInToolInterface) is switched on for the first time when this turns true. A row
     * left behind by a deleted or deactivated admin switches nothing on: nobody can use it.
     */
    public function isGrantedToAnyone(string $skillName): bool
    {
        $connection = $this->resourceConnection->getConnection();

        return (bool)$connection->fetchOne(
            $connection->select()
                ->from(['sp' => $this->resourceConnection->getTableName('mago_skill_permission')], ['entity_id'])
                ->join(
                    ['u' => $this->resourceConnection->getTableName('admin_user')],
                    'u.user_id = sp.admin_user_id AND u.is_active = 1',
                    []
                )
                ->where('sp.skill_name = ?', $skillName)
                ->where('sp.permission IN (?)', ['read', 'write'])
                ->limit(1)
        );
    }

    /**
     * Every stored row for the skill, for telling a grant that is new or raised from one that is
     * only kept.
     *
     * @return array<int, string> admin user id => permission
     */
    public function permissionsFor(string $skillName): array
    {
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchPairs(
            $connection->select()
                ->from($this->resourceConnection->getTableName('mago_skill_permission'), ['admin_user_id', 'permission'])
                ->where('skill_name = ?', $skillName)
        );

        $permissions = [];
        foreach ($rows as $adminUserId => $permission) {
            $permissions[(int)$adminUserId] = (string)$permission;
        }

        return $permissions;
    }

    private function getPermission(int $adminUserId, string $skillName): ?string
    {
        if (!isset($this->permissionsByUser[$adminUserId])) {
            $connection = $this->resourceConnection->getConnection();
            $table = $this->resourceConnection->getTableName('mago_skill_permission');

            $this->permissionsByUser[$adminUserId] = $connection->fetchPairs(
                $connection->select()
                    ->from($table, ['skill_name', 'permission'])
                    ->where('admin_user_id = ?', $adminUserId)
            );
        }

        return $this->permissionsByUser[$adminUserId][$skillName] ?? null;
    }
}
