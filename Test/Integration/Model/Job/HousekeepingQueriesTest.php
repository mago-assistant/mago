<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Model\Job;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use MagoAssistant\Mago\Api\Automation\NewAutomation;
use MagoAssistant\Mago\Api\Automation\Recipients;
use MagoAssistant\Mago\Api\Automation\Schedule;
use MagoAssistant\Mago\Api\ConversationRepositoryInterface;
use MagoAssistant\Mago\Api\Job\FieldChange;
use MagoAssistant\Mago\Api\Job\ItemOutcome;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Model\Automation\AutomationRepositoryInterface;
use MagoAssistant\Mago\Model\ChangeLog\ChangeLogInterface;
use MagoAssistant\Mago\Model\Housekeeping\Retention;
use MagoAssistant\Mago\Model\Job\JobItemRepositoryInterface;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;
use MagoAssistant\Mago\Model\Job\WaitingJobs;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The SQL behind the hourly upkeep: which jobs wait too long, and what is old enough to remove
 */
final class HousekeepingQueriesTest extends TestCase
{
    private JobFixture $fixture;
    private JobRepositoryInterface $jobs;
    private ResourceConnection $resourceConnection;

    protected function setUp(): void
    {
        $objectManager = MagentoObjectManager::get();
        $this->jobs = $objectManager->get(JobRepositoryInterface::class);
        $this->resourceConnection = $objectManager->get(ResourceConnection::class);
        $this->fixture = new JobFixture($this->resourceConnection, $this->jobs);
    }

    protected function tearDown(): void
    {
        $this->fixture->removeEverything();
    }

    #[Test]
    public function itFindsJobsWhoseProposalsWaitedTooLongAndRemindsOnce(): void
    {
        $old = $this->fixture->createJob($this->fixture->products(1), true);
        $recent = $this->fixture->createJob($this->fixture->products(1), true);
        $this->givenUpdatedHoursAgo($old, 30);
        $waitingJobs = MagentoObjectManager::get()->create(WaitingJobs::class);

        $found = array_intersect($waitingJobs->unremindedFor(24), [$old, $recent]);
        $waitingJobs->markReminded($old);

        self::assertSame([$old], array_values($found));
        self::assertNotContains($old, $waitingJobs->unremindedFor(24));
        self::assertContains($old, $waitingJobs->untouchedFor(24), 'A reminder does not postpone the expiry');
    }

    #[Test]
    public function aStatusChangeAllowsANewReminder(): void
    {
        $jobId = $this->fixture->createJob($this->fixture->products(1), true);
        $waitingJobs = MagentoObjectManager::get()->create(WaitingJobs::class);
        $waitingJobs->markReminded($jobId);

        $this->jobs->transition($jobId, [JobStatus::Paused], JobStatus::Queued);
        $this->jobs->transition($jobId, [JobStatus::Queued], JobStatus::Paused);
        $this->givenUpdatedHoursAgo($jobId, 30);

        self::assertContains($jobId, $waitingJobs->unremindedFor(24));
    }

    #[Test]
    public function itRemovesFinishedJobsAfterTheirTimeAndKeepsTheirChangeLog(): void
    {
        $old = $this->fixture->createJob($this->fixture->products(1));
        $running = $this->fixture->createJob($this->fixture->products(1));
        $recent = $this->fixture->createJob($this->fixture->products(1));
        $this->logChange($old);
        $this->jobs->changeStatus($old, JobStatus::Completed);
        $this->jobs->changeStatus($recent, JobStatus::Completed);
        $this->givenFinishedDaysAgo($old, 100);
        $this->givenFinishedDaysAgo($running, 100);

        MagentoObjectManager::get()->create(Retention::class)->removeFinishedJobs(90);

        self::assertNull($this->jobs->getById($old));
        self::assertNotNull($this->jobs->getById($running));
        self::assertNotNull($this->jobs->getById($recent));
        self::assertSame(1, $this->changeLogRowsOf(JobFixture::ADMIN_USER_ID));
    }

    #[Test]
    public function editingAProposalCountsAsActivitySoItDoesNotExpire(): void
    {
        $jobId = $this->fixture->createJob($this->fixture->products(1), true);
        $items = MagentoObjectManager::get()->get(JobItemRepositoryInterface::class);
        $item = $items->itemsWithStatus($jobId, ItemStatus::Proposed, 1)[0];
        $items->saveOutcome($item->id, ItemOutcome::proposed([new FieldChange('meta_description', null, 'Written by the AI')]));
        $this->givenUpdatedHoursAgo($jobId, 400);
        $waitingJobs = MagentoObjectManager::get()->create(WaitingJobs::class);
        $foundBefore = in_array($jobId, $waitingJobs->untouchedFor(24), true);

        $items->reviseProposal($jobId, $item->id, 'meta_description', 'Written by michiel', 'Edited by michiel.');

        self::assertTrue($foundBefore);
        self::assertNotContains($jobId, $waitingJobs->untouchedFor(24));
    }

    #[Test]
    public function itRemovesTheItemsOfAnOldJobBeforeTheJobItself(): void
    {
        $jobId = $this->fixture->createJob($this->fixture->products(3));
        $this->jobs->changeStatus($jobId, JobStatus::Completed);
        $this->givenFinishedDaysAgo($jobId, 100);

        $removed = MagentoObjectManager::get()->create(Retention::class)->removeFinishedJobs(90);

        $connection = $this->resourceConnection->getConnection();
        self::assertGreaterThanOrEqual(1, $removed);
        self::assertNull($this->jobs->getById($jobId));
        self::assertSame('0', (string)$connection->fetchOne(
            $connection->select()->from($this->resourceConnection->getTableName('mago_job_item'), ['COUNT(*)'])->where('job_id = ?', $jobId)
        ));
    }

    #[Test]
    public function itKeepsAnOldRunAsLongAsItsAnswerCanBeReadAndRemovesTheOthers(): void
    {
        $objectManager = MagentoObjectManager::get();
        $automations = $objectManager->get(AutomationRepositoryInterface::class);
        $automationId = $automations->create(
            new NewAutomation(JobFixture::ADMIN_USER_ID, 'Daily revenue', 'scheduled_prompt', [], Schedule::fromArray(['frequency' => Schedule::DAILY, 'time' => '08:00']), Recipients::fromArray([])),
            new \DateTimeImmutable('+1 day')
        );
        $withAnswer = $automations->startRun($automationId);
        $withoutAnswer = $automations->startRun($automationId);
        $recent = $automations->startRun($automationId);
        $conversationId = $objectManager->get(ConversationRepositoryInterface::class)->create(JobFixture::ADMIN_USER_ID);
        $runs = $this->resourceConnection->getTableName('mago_automation_run');
        $connection = $this->resourceConnection->getConnection();
        $connection->update($runs, ['conversation_id' => $conversationId], ['entity_id = ?' => $withAnswer]);
        $connection->update($runs, ['started_at' => new Expression('NOW() - INTERVAL 100 DAY')], ['entity_id IN (?)' => [$withAnswer, $withoutAnswer]]);

        $objectManager->create(Retention::class)->removeAutomationRuns(90);

        $left = array_map('intval', $connection->fetchCol($connection->select()->from($runs, ['entity_id'])->where('automation_id = ?', $automationId)));
        sort($left);
        $connection->delete($this->resourceConnection->getTableName('mago_automation'), ['entity_id = ?' => $automationId]);
        $connection->delete($this->resourceConnection->getTableName('mago_conversation'), ['entity_id = ?' => $conversationId]);
        self::assertSame([$withAnswer, $recent], $left);
    }

    #[Test]
    public function itRemovesChangeLogEntriesAfterTheirTime(): void
    {
        $jobId = $this->fixture->createJob($this->fixture->products(2));
        $this->logChange($jobId);
        $connection = $this->resourceConnection->getConnection();
        $connection->update(
            $this->resourceConnection->getTableName('mago_change_log'),
            ['created_at' => new Expression('NOW() - INTERVAL 400 DAY')],
            ['admin_user_id = ?' => JobFixture::ADMIN_USER_ID]
        );
        $this->logChange($jobId);

        MagentoObjectManager::get()->create(Retention::class)->removeChangeLog(365);

        self::assertSame(1, $this->changeLogRowsOf(JobFixture::ADMIN_USER_ID));
    }

    private function logChange(int $jobId): void
    {
        $item = MagentoObjectManager::get()->get(JobItemRepositoryInterface::class)->itemsWithStatus($jobId, ItemStatus::Pending, 1)[0];
        MagentoObjectManager::get()->get(ChangeLogInterface::class)->recordJobItem(
            $this->jobs->getById($jobId),
            $item,
            ItemOutcome::applied([new FieldChange('status', '1', '2')])
        );
    }

    private function changeLogRowsOf(int $adminUserId): int
    {
        $connection = $this->resourceConnection->getConnection();

        return (int)$connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName('mago_change_log'), ['COUNT(*)'])
                ->where('admin_user_id = ?', $adminUserId)
        );
    }

    private function givenUpdatedHoursAgo(int $jobId, int $hours): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->resourceConnection->getTableName('mago_job'),
            ['updated_at' => new Expression(sprintf('NOW() - INTERVAL %d HOUR', $hours))],
            ['entity_id = ?' => $jobId]
        );
    }

    private function givenFinishedDaysAgo(int $jobId, int $days): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->resourceConnection->getTableName('mago_job'),
            ['finished_at' => new Expression(sprintf('NOW() - INTERVAL %d DAY', $days))],
            ['entity_id = ?' => $jobId]
        );
    }
}
