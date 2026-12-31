<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Service\Automation;

use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Service\Automation\Handler\HealthCheck;
use MagoAssistant\Mago\Service\Automation\Handler\HealthProbe;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The health checks against Magento's own cron history and record tables
 */
final class HealthProbeTest extends TestCase
{
    private const JOB_CODE = 'mago_integration_test_job';

    private ResourceConnection $resourceConnection;
    private HealthProbe $probe;

    protected function setUp(): void
    {
        $objectManager = MagentoObjectManager::get();
        $this->resourceConnection = $objectManager->get(ResourceConnection::class);
        $this->probe = $objectManager->create(HealthProbe::class);
    }

    protected function tearDown(): void
    {
        $this->resourceConnection->getConnection()->delete(
            $this->resourceConnection->getTableName('cron_schedule'),
            ['job_code = ?' => self::JOB_CODE]
        );
    }

    #[Test]
    public function aCronJobThatSucceededRecentlyPasses(): void
    {
        $this->givenCronRun('success', '-30 minutes');

        self::assertNull($this->probe->problem($this->cronCheck(2), $this->now()));
    }

    #[Test]
    public function aCronJobThatOnlyFailedSinceSaysWhenItLastWorked(): void
    {
        $this->givenCronRun('success', '-5 hours');
        $this->givenCronRun('error', '-10 minutes');

        $problem = $this->probe->problem($this->cronCheck(2), $this->now());

        self::assertStringContainsString('has not run successfully since', (string)$problem);
    }

    #[Test]
    public function aCronJobThatIsNotScheduledSaysSo(): void
    {
        self::assertStringContainsString('is not in Magento\'s cron schedule', (string)$this->probe->problem($this->cronCheck(2), $this->now()));
    }

    #[Test]
    public function aDailyJobWhoseSuccessMagentoAlreadyForgotPasses(): void
    {
        $this->givenCronRun('pending', '+20 hours');

        self::assertNull($this->probe->problem($this->cronCheck(26), $this->now()));
    }

    #[Test]
    public function aJobThatWasDueButNeverRanPointsAtCron(): void
    {
        $this->givenCronRun('pending', '-5 hours');

        self::assertStringContainsString('was due at', (string)$this->probe->problem($this->cronCheck(2), $this->now()));
    }

    #[Test]
    public function newRecordsAreCheckedAgainstTheNewestOne(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $newest = $connection->fetchOne(
            $connection->select()->from($this->resourceConnection->getTableName('sales_order'), ['MAX(created_at)'])
        );
        if (!is_string($newest) || $newest === '') {
            self::markTestSkipped('The shop has no orders to check against.');
        }
        $justAfter = new \DateTimeImmutable($newest . ' +1 hour', new \DateTimeZone('UTC'));
        $check = HealthCheck::fromArray(['type' => HealthCheck::NEW_RECORDS, 'records' => 'orders', 'max_hours' => 2]);

        self::assertNull($this->probe->problem($check, $justAfter));
        self::assertStringContainsString('No new orders came in for 2 hours', (string)$this->probe->problem($check, $justAfter->modify('+5 hours')));
    }

    private function cronCheck(int $maxHours): HealthCheck
    {
        return HealthCheck::fromArray(['type' => HealthCheck::CRON_JOB, 'job_code' => self::JOB_CODE, 'max_hours' => $maxHours]);
    }

    private function givenCronRun(string $status, string $finishedAgo): void
    {
        $finished = $this->now()->modify($finishedAgo)->format('Y-m-d H:i:s');
        $this->resourceConnection->getConnection()->insert($this->resourceConnection->getTableName('cron_schedule'), [
            'job_code' => self::JOB_CODE,
            'status' => $status,
            'scheduled_at' => $finished,
            'executed_at' => $finished,
            'finished_at' => $finished,
        ]);
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
