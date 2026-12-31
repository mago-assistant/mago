<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Automation\Handler\HealthCheck;
use MagoAssistant\Mago\Service\Automation\Handler\HealthProbeInterface;

/**
 * Every check passes until a test says it fails
 */
final class FakeHealthProbe implements HealthProbeInterface
{
    /** @var array<string, string> check key => problem */
    private array $problems = [];

    public function givenFailing(string $key, string $problem): void
    {
        $this->problems[$key] = $problem;
    }

    public function givenPassing(string $key): void
    {
        unset($this->problems[$key]);
    }

    public function problem(HealthCheck $check, \DateTimeImmutable $now): ?string
    {
        return $this->problems[$check->key()] ?? null;
    }
}
