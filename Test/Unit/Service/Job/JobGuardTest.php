<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Job;

use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Service\Job\JobGuard;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class JobGuardTest extends TestCase
{
    #[Test]
    public function itPointsAtResumeWhenNothingWaitsForApproval(): void
    {
        $stop = (new JobGuard())->stop($this->job(), [ItemStatus::Failed->value => 3, ItemStatus::Applied->value => 7, ItemStatus::Pending->value => 4]);

        self::assertStringContainsString('Click Resume to do the other 4 anyway', (string)$stop?->message);
    }

    #[Test]
    public function itOffersResumeAndSaysTheWaitingChangesStay(): void
    {
        $stop = (new JobGuard())->stop($this->job(), [ItemStatus::Failed->value => 2, ItemStatus::Proposed->value => 11, ItemStatus::Pending->value => 1]);

        self::assertStringContainsString('Click Resume to do the other 1 anyway', (string)$stop?->message);
        self::assertStringContainsString('The 11 changes that wait below stay until you approve or reject them.', (string)$stop?->message);
    }

    private function job(): Job
    {
        return new Job(1, 'fake_update', 7, null, 'Meta titles', [JobGuard::MAX_FAILURE_RATIO => 0.1], JobStatus::Running, '');
    }
}
