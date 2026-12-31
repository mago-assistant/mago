<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Model\Job;

use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Model\Job\JobRepository;
use MagoAssistant\Mago\Service\Job\JobEvents;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeEventManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Other modules hear about jobs through Magento events, whoever changed the job
 */
final class JobEventsTest extends TestCase
{
    private FakeEventManager $eventManager;
    private JobRepository $jobs;
    private JobFixture $fixture;

    protected function setUp(): void
    {
        $objectManager = MagentoObjectManager::get();
        $this->eventManager = new FakeEventManager();
        $this->jobs = $objectManager->create(JobRepository::class, [
            'events' => $objectManager->create(JobEvents::class, ['eventManager' => $this->eventManager]),
        ]);
        $this->fixture = new JobFixture($objectManager->get(ResourceConnection::class), $this->jobs);
    }

    protected function tearDown(): void
    {
        $this->fixture->removeEverything();
    }

    #[Test]
    public function itAnnouncesANewJobAndEveryChangeOfItsStatus(): void
    {
        $jobId = $this->fixture->createJob($this->fixture->products(1));

        $this->jobs->transition($jobId, [JobStatus::Queued], JobStatus::Running);
        $this->jobs->transition($jobId, [JobStatus::Running], JobStatus::Running, 'Same status, new message');
        $this->jobs->changeStatus($jobId, JobStatus::Completed);

        self::assertSame([$jobId], array_map(static fn (array $data): int => $data['job']->id, $this->eventManager->dataOf(JobEvents::CREATED)));
        self::assertSame(
            [[JobStatus::Queued, JobStatus::Running], [JobStatus::Running, JobStatus::Completed]],
            array_map(static fn (array $data): array => [$data['previous_status'], $data['job']->status], $this->eventManager->dataOf(JobEvents::STATUS_CHANGED))
        );
    }

    #[Test]
    public function itAnnouncesAJobThatWaitsForApprovalWithHowManyChangesWait(): void
    {
        $jobId = $this->fixture->createJob($this->fixture->products(3), true);

        self::assertSame([[$jobId, 3]], array_map(
            static fn (array $data): array => [$data['job']->id, $data['proposals']],
            $this->eventManager->dataOf(JobEvents::AWAITS_APPROVAL)
        ));
    }
}
