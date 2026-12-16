<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Model\Automation;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\ManagerInterface;
use MagoAssistant\Mago\Api\Automation\NewAutomation;
use MagoAssistant\Mago\Api\Automation\Recipients;
use MagoAssistant\Mago\Api\Automation\RunResult;
use MagoAssistant\Mago\Api\Automation\RunStatus;
use MagoAssistant\Mago\Api\Automation\Schedule;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Model\Automation\AutomationRepositoryInterface;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;
use MagoAssistant\Mago\Service\Automation\Notification\Notified;
use MagoAssistant\Mago\Service\Job\JobEvents;
use MagoAssistant\Mago\Test\Integration\Model\Job\JobFixture;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A run that waited for approval follows its job once the job is done or cancelled
 */
final class RunOutcomesTest extends TestCase
{
    private const ADMIN_USER_ID = 555303;

    private AutomationRepositoryInterface $automations;
    private ResourceConnection $resourceConnection;
    private JobFixture $fixture;
    private int $jobId = 0;

    protected function setUp(): void
    {
        $this->automations = MagentoObjectManager::get()->get(AutomationRepositoryInterface::class);
        $this->resourceConnection = MagentoObjectManager::get()->get(ResourceConnection::class);
        $this->fixture = new JobFixture($this->resourceConnection, MagentoObjectManager::get()->get(JobRepositoryInterface::class));
        $this->jobId = $this->fixture->createJob($this->fixture->products(1), true);
    }

    protected function tearDown(): void
    {
        $this->resourceConnection->getConnection()->delete(
            $this->resourceConnection->getTableName('mago_automation'),
            ['admin_user_id = ?' => self::ADMIN_USER_ID]
        );
        $this->fixture->removeEverything();
    }

    #[Test]
    public function aCancelledJobEndsTheWaitOfItsRun(): void
    {
        $automationId = $this->waitingAutomation();

        MagentoObjectManager::get()->get(ManagerInterface::class)->dispatch(JobEvents::STATUS_CHANGED, [
            'job' => new Job($this->jobId, 'product_update', self::ADMIN_USER_ID, null, 'Sync', [], JobStatus::Cancelled, ''),
            'previous_status' => JobStatus::Paused,
        ]);

        $connection = $this->resourceConnection->getConnection();
        self::assertSame(RunStatus::NothingToDo->value, $connection->fetchOne(
            $connection->select()->from($this->resourceConnection->getTableName('mago_automation_run'), ['status'])->where('automation_id = ?', $automationId)
        ));
        self::assertSame(RunStatus::NothingToDo->value, $connection->fetchOne(
            $connection->select()->from($this->resourceConnection->getTableName('mago_automation'), ['last_run_status'])->where('entity_id = ?', $automationId)
        ));
    }

    private function waitingAutomation(): int
    {
        $automationId = $this->automations->create(
            new NewAutomation(
                self::ADMIN_USER_ID,
                'Mago run outcome test',
                'category_sync',
                [],
                Schedule::fromArray(['frequency' => Schedule::DAILY, 'time' => '08:00']),
                Recipients::fromArray([])
            ),
            new \DateTimeImmutable('+1 day', new \DateTimeZone('UTC'))
        );
        $result = new RunResult(RunStatus::WaitingForApproval, 'Waits in job.', jobId: $this->jobId);
        $this->automations->finishRun($this->automations->startRun($automationId), $result, new Notified());
        $this->automations->recordRun($automationId, $result);

        return $automationId;
    }
}
