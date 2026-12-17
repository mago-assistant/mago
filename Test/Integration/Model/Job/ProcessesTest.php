<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Model\Job;

use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;
use MagoAssistant\Mago\Model\Job\Processes;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ProcessesTest extends TestCase
{
    private JobFixture $fixture;
    private JobRepositoryInterface $jobs;
    private Processes $processes;

    protected function setUp(): void
    {
        $objectManager = MagentoObjectManager::get();
        $this->jobs = $objectManager->get(JobRepositoryInterface::class);
        $this->fixture = new JobFixture($objectManager->get(ResourceConnection::class), $this->jobs);
        $this->processes = $objectManager->create(Processes::class);
    }

    protected function tearDown(): void
    {
        $this->fixture->removeEverything();
    }

    #[Test]
    public function itGroupsJobsByWhatTheyNeedAndCountsWhatWaitsOrRunsOnTheBadge(): void
    {
        $badgeBefore = $this->processes->overview(false)['badge'];
        $waiting = $this->fixture->createJob($this->fixture->products(1), true, 'Waiting job');
        $this->jobs->updateCounters($waiting, ['proposed' => 1]);
        $this->fixture->createJob($this->fixture->products(1), false, 'Later job', new \DateTimeImmutable('+1 day', new \DateTimeZone('UTC')));

        $overview = $this->processes->overview(false);

        self::assertSame($badgeBefore + 1, $overview['badge']);
        self::assertContains('Waiting job', $this->titles($overview, 'waiting'));
        self::assertContains('Later job', $this->titles($overview, 'scheduled'));
        self::assertNotContains('Later job', $this->titles($overview, 'running'));
    }

    #[Test]
    public function theBadgeLeavesOutAJobThatAnAdminPausedWithNothingToApprove(): void
    {
        $before = $this->processes->badge();
        $paused = $this->fixture->createJob($this->fixture->products(1), false, 'Paused job');
        $this->jobs->changeStatus($paused, JobStatus::Paused);
        $waiting = $this->fixture->createJob($this->fixture->products(1), true, 'Waiting job');
        $this->jobs->updateCounters($waiting, ['proposed' => 1]);

        self::assertSame($before + 1, $this->processes->badge());
    }

    #[Test]
    public function itLeavesAutomationsOutForAnAdminWhoCannotSeeThem(): void
    {
        $lines = array_column(array_merge(...array_column($this->processes->overview(false)['groups'], 'entries')), 'line');

        self::assertSame([], array_filter($lines, static fn (string $line): bool => str_starts_with($line, 'Automation, next run')));
    }

    /**
     * @param array{groups: list<array{key: string, entries: list<array<string, mixed>>}>} $overview
     * @return list<string>
     */
    private function titles(array $overview, string $key): array
    {
        $group = array_values(array_filter($overview['groups'], static fn (array $group): bool => $group['key'] === $key))[0];

        return array_column($group['entries'], 'title');
    }
}
