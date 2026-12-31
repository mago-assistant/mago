<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Job\JobStarterInterface;

/**
 * Records which jobs were asked to start now
 */
final class FakeJobStarter implements JobStarterInterface
{
    /** @var list<int> */
    private array $started = [];

    public function start(int $jobId): void
    {
        $this->started[] = $jobId;
    }

    /**
     * @return list<int>
     */
    public function started(): array
    {
        return $this->started;
    }
}
