<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Job;

use Magento\Framework\Escaper;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Api\Job\NewJob;
use MagoAssistant\Mago\Api\Job\NewJobItem;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Model\Config\AutomationsConfig;
use MagoAssistant\Mago\Model\Config\JobsConfig;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Job\JobControl;
use MagoAssistant\Mago\Service\Job\JobHousekeeping;
use MagoAssistant\Mago\Service\Job\JobStatusMessage;
use MagoAssistant\Mago\Service\Job\Reminder\JobReminder;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAdminDirectory;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeBackendUrl;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobStarter;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobStore;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLogger;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeReminderChannel;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeRetention;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeScopeConfig;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeStoreTimezone;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeWaitingJobs;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class JobHousekeepingTest extends TestCase
{
    private const ADMIN_USER_ID = 7;

    private FakeJobStore $store;
    private FakeWaitingJobs $waitingJobs;
    private FakeReminderChannel $channel;
    private FakeRetention $retention;
    private FakeAdminDirectory $admins;

    protected function setUp(): void
    {
        $this->store = new FakeJobStore();
        $this->waitingJobs = new FakeWaitingJobs();
        $this->channel = new FakeReminderChannel();
        $this->retention = new FakeRetention();
        $this->admins = (new FakeAdminDirectory())->withAdmin(self::ADMIN_USER_ID, 'cathy@example.com', 'Cathy Manager');
    }

    #[Test]
    public function itRemindsTheOwnerOnceByEmailAndInTheInbox(): void
    {
        $jobId = $this->waitingJob(3);
        $this->waitingJobs->withJobUntouchedFor($jobId, 30);

        $this->housekeeping()->run();
        $this->housekeeping()->run();

        self::assertSame(['cathy@example.com'], array_column($this->channel->emails(), 'to'));
        self::assertSame('"Short descriptions" still waits for your approval', $this->channel->emails()[0]['subject']);
        self::assertStringContainsString('3 proposed changes wait for your decision', $this->channel->emails()[0]['html']);
        self::assertStringContainsString('If nobody decides by Mar 23, 2026', $this->channel->notices()[0]['summary']);
        self::assertCount(1, $this->channel->notices());
    }

    #[Test]
    public function anAdminWithSeveralWaitingJobsGetsOneReminderForAllOfThem(): void
    {
        $this->waitingJobs->withJobUntouchedFor($this->waitingJob(2), 30)->withJobUntouchedFor($this->waitingJob(1), 40);

        $this->housekeeping()->run();

        self::assertCount(1, $this->channel->emails());
        self::assertCount(1, $this->channel->notices());
        self::assertSame('2 jobs still wait for your approval', $this->channel->emails()[0]['subject']);
        self::assertSame(2, substr_count($this->channel->emails()[0]['html'], '<li>'));
    }

    #[Test]
    public function aReminderThatReachedNobodyIsTriedAgainNextRun(): void
    {
        $this->waitingJobs->withJobUntouchedFor($this->waitingJob(2), 30);
        $this->channel->givenUnreachable();

        $this->housekeeping()->run();
        $this->channel->givenReachableAgain();
        $this->housekeeping()->run();

        self::assertCount(1, $this->channel->notices());
        self::assertCount(1, $this->channel->emails());
    }

    #[Test]
    public function itRemindsNobodyBeforeTheTimeIsUp(): void
    {
        $this->waitingJobs->withJobUntouchedFor($this->waitingJob(2), 23);

        $this->housekeeping()->run();

        self::assertSame([], $this->channel->notices());
    }

    #[Test]
    public function aDeactivatedOwnerGetsNoEmailButTheInboxStillShowsIt(): void
    {
        $this->admins->withAdmin(self::ADMIN_USER_ID, 'cathy@example.com', 'Cathy Manager', false);
        $this->waitingJobs->withJobUntouchedFor($this->waitingJob(1), 30);

        $this->housekeeping()->run();

        self::assertSame([], $this->channel->emails());
        self::assertStringContainsString('1 proposed change waits', $this->channel->notices()[0]['summary']);
    }

    #[Test]
    public function itRejectsProposalsNobodyDecidedOnInTimeAndCompletesTheJob(): void
    {
        $jobId = $this->waitingJob(2);
        $this->waitingJobs->withJobUntouchedFor($jobId, 14 * 24);

        $this->housekeeping()->run();

        self::assertSame(['expired' => 2], $this->store->countByStatus($jobId));
        self::assertSame(JobStatus::Completed, $this->store->getById($jobId)?->status);
        self::assertSame([], $this->channel->notices());
        self::assertStringContainsString(
            'within 14 days, so it expired',
            $this->store->itemMessage($this->store->itemsWithStatus($jobId, ItemStatus::Expired, 1)[0]->id)
        );
    }

    #[Test]
    public function zeroSwitchesRemindersExpiryAndRemovalOff(): void
    {
        $jobId = $this->waitingJob(2);
        $this->waitingJobs->withJobUntouchedFor($jobId, 1000 * 24);

        $this->housekeeping([
            JobsConfig::XML_PATH_REMIND_AFTER_HOURS => '0',
            JobsConfig::XML_PATH_PROPOSAL_EXPIRY_DAYS => '0',
            JobsConfig::XML_PATH_KEEP_JOBS_DAYS => '0',
            JobsConfig::XML_PATH_KEEP_CHANGE_LOG_DAYS => '0',
            AutomationsConfig::XML_PATH_KEEP_RUNS_DAYS => '0',
        ])->run();

        self::assertSame([], $this->channel->notices());
        self::assertSame(['proposed' => 2], $this->store->countByStatus($jobId));
        self::assertSame([], $this->retention->removed());
    }

    #[Test]
    public function itRemovesOldRecordsAfterTheDefaultPeriods(): void
    {
        $this->housekeeping()->run();

        self::assertSame(['jobs' => 90, 'change_log' => 365, 'automation_runs' => 90], $this->retention->removed());
    }

    #[Test]
    public function itSendsNoRemindersWhileBackgroundJobsAreSwitchedOff(): void
    {
        $this->waitingJobs->withJobUntouchedFor($this->waitingJob(2), 30);

        $this->housekeeping([JobsConfig::XML_PATH_ENABLED => '0'])->run();

        self::assertSame([], $this->channel->notices());
    }

    private function waitingJob(int $proposals): int
    {
        return $this->store->create(new NewJob(
            'fake_update',
            self::ADMIN_USER_ID,
            'Short descriptions',
            [],
            array_map(static fn (int $id): NewJobItem => new NewJobItem('product', (string)$id), range(1, $proposals)),
            null,
            null,
            null,
            true
        ));
    }

    /**
     * @param array<string, string> $config
     */
    private function housekeeping(array $config = []): JobHousekeeping
    {
        $scopeConfig = new FakeScopeConfig($config + ['mago/general/enabled' => '1', JobsConfig::XML_PATH_ENABLED => '1']);
        $jobsConfig = new JobsConfig($scopeConfig);
        $errorReporter = new ErrorReporter(new ErrorLogger(new FakeLogger(), new Json()), new PiiHeuristic());

        return new JobHousekeeping(
            $jobsConfig,
            new AutomationsConfig($scopeConfig),
            $this->waitingJobs,
            new JobControl($this->store, $this->store, new JobStatusMessage(), new FakeJobStarter()),
            $this->store,
            new JobReminder($this->admins, $this->channel, $this->store, $jobsConfig, new Escaper(), new FakeBackendUrl(), $errorReporter, $this->waitingJobs, new FakeStoreTimezone()),
            $this->retention
        );
    }
}
