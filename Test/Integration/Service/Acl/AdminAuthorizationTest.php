<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Service\Acl;

use Magento\Authorization\Model\Acl\Role\Group as RoleGroup;
use Magento\Authorization\Model\ResourceModel\Role as RoleResource;
use Magento\Authorization\Model\RoleFactory;
use Magento\Authorization\Model\RulesFactory;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Acl\Builder;
use Magento\Framework\Authorization\PolicyInterface;
use Magento\User\Model\ResourceModel\User as UserResource;
use Magento\User\Model\UserFactory;
use MagoAssistant\Mago\Service\Api\InProcess\AdminAuthorizationFactory;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Since Magento 2.4.8 the shared ACL holds only the role checked first in a process. Cron and the
 * queue consumer check several admins one after another, so their checks must not depend on it.
 */
final class AdminAuthorizationTest extends TestCase
{
    private const PRODUCTS = 'Magento_Catalog::products';
    private const ORDERS = 'Magento_Sales::sales';

    /** @var list<int> */
    private array $roleIds = [];

    /** @var list<int> */
    private array $userIds = [];

    protected function tearDown(): void
    {
        $objectManager = MagentoObjectManager::get();
        foreach ($this->userIds as $userId) {
            $user = $objectManager->get(UserFactory::class)->create()->load($userId);
            $objectManager->get(UserResource::class)->delete($user);
        }
        foreach ($this->roleIds as $roleId) {
            $role = $objectManager->get(RoleFactory::class)->create()->load($roleId);
            $objectManager->get(RoleResource::class)->delete($role);
        }
        $objectManager->get(Builder::class)->resetRuntimeAcl();
    }

    #[Test]
    public function eachAdminGetsTheirOwnRoleAfterMagentoCheckedAnotherRoleFirst(): void
    {
        $objectManager = MagentoObjectManager::get();
        [$productsRole, $productsAdmin] = $this->givenAdminWithRole('products', [self::PRODUCTS]);
        [, $ordersAdmin] = $this->givenAdminWithRole('orders', [self::ORDERS]);
        $objectManager->get(Builder::class)->resetRuntimeAcl();
        $objectManager->get(PolicyInterface::class)->isAllowed((string)$productsRole, self::PRODUCTS);
        $authorizations = $objectManager->create(AdminAuthorizationFactory::class);

        $answers = [
            'orders admin, orders' => $authorizations->create($ordersAdmin)->isAllowed(self::ORDERS),
            'orders admin, products' => $authorizations->create($ordersAdmin)->isAllowed(self::PRODUCTS),
            'products admin, products' => $authorizations->create($productsAdmin)->isAllowed(self::PRODUCTS),
            'products admin, orders' => $authorizations->create($productsAdmin)->isAllowed(self::ORDERS),
        ];

        self::assertSame(
            ['orders admin, orders' => true, 'orders admin, products' => false, 'products admin, products' => true, 'products admin, orders' => false],
            $answers
        );
    }

    /**
     * @param list<string> $resources
     * @return array{int, int} role id, admin user id
     */
    private function givenAdminWithRole(string $name, array $resources): array
    {
        $objectManager = MagentoObjectManager::get();
        $suffix = $name . '-' . bin2hex(random_bytes(3));
        $role = $objectManager->get(RoleFactory::class)->create()
            ->setRoleName('Mago test ' . $suffix)
            ->setRoleType(RoleGroup::ROLE_TYPE)
            ->setUserType(UserContextInterface::USER_TYPE_ADMIN)
            ->setParentId(0);
        $objectManager->get(RoleResource::class)->save($role);
        $this->roleIds[] = (int)$role->getId();
        $objectManager->get(RulesFactory::class)->create()->setRoleId($role->getId())->setResources(array_merge(['Magento_Backend::admin'], $resources))->saveRel();

        $user = $objectManager->get(UserFactory::class)->create()->setData([
            'username' => 'mago-acl-' . $suffix,
            'firstname' => 'Mago',
            'lastname' => 'Test',
            'email' => 'mago-acl-' . $suffix . '@example.com',
            'password' => 'Test' . bin2hex(random_bytes(6)) . '1!',
            'is_active' => 1,
        ]);
        $user->setRoleId((int)$role->getId());
        $objectManager->get(UserResource::class)->save($user);
        $this->userIds[] = (int)$user->getId();

        return [(int)$role->getId(), (int)$user->getId()];
    }
}
