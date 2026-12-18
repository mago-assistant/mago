<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Job;

use MagoAssistant\Mago\Api\Job\NewJob;
use MagoAssistant\Mago\Api\Job\NewJobItem;
use MagoAssistant\Mago\Service\Acl\ActingAdmin;
use MagoAssistant\Mago\Service\Job\JobPermission;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAdminsAuthorizationFactory;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobHandler;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Approving another admin's proposed changes saves them, so it needs the same rights as the change
 */
final class JobPermissionTest extends TestCase
{
    private const OWNER = 7;
    private const PRODUCTS = 'Magento_Catalog::products';

    #[Test]
    public function itLetsOnlyAnApproverWithTheJobsPermissionsApprove(): void
    {
        $store = new FakeJobStore();
        $job = $store->getById($store->create(new NewJob('fake_update', self::OWNER, 'Texts', [], [new NewJobItem('product', '1')])));
        $handler = new FakeJobHandler(new ActingAdmin(), [self::PRODUCTS]);
        $authorizations = new FakeAdminsAuthorizationFactory([8 => [self::PRODUCTS], 9 => ['MagoAssistant_Mago::jobs_manage']]);
        $permission = new JobPermission($authorizations);

        self::assertNotNull($job);
        self::assertTrue($permission->mayApprove($job, $handler, $authorizations->create(8)));
        self::assertFalse($permission->mayApprove($job, $handler, $authorizations->create(9)));
    }
}
