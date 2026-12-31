<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Automation\Handler;

use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Api\Automation\AutomationStatus;
use MagoAssistant\Mago\Api\Automation\Recipients;
use MagoAssistant\Mago\Api\Automation\RunStatus;
use MagoAssistant\Mago\Api\Automation\Schedule;
use MagoAssistant\Mago\Service\Automation\Handler\HealthCheckHandler;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeClock;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeHealthProbe;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The automations that act on products and on the health of the store, without the AI
 */
final class RuleHandlersTest extends TestCase
{
    private const ADMIN_USER_ID = 7;

    #[Test]
    public function aHealthCheckSpeaksUpWhenACheckStartsFailingAndOnceMoreWhenItRecovers(): void
    {
        $probe = new FakeHealthProbe();
        $handler = new HealthCheckHandler($probe, new FakeClock());
        $automation = $this->automation(HealthCheckHandler::TYPE, $handler->normalise(['checks' => [
            ['type' => 'cron_job', 'job_code' => 'reviews_import', 'max_hours' => 24],
            ['type' => 'new_records', 'records' => 'orders', 'max_hours' => 12],
        ]]));

        $healthy = $handler->run($automation);
        $probe->givenFailing('cron_job:reviews_import', 'The cron job reviews_import has not succeeded since yesterday.');
        $failing = $handler->run($this->withState($automation, (array)$healthy->state));
        $stillFailing = $handler->run($this->withState($automation, (array)$failing->state));
        $probe->givenPassing('cron_job:reviews_import');
        $recovered = $handler->run($this->withState($automation, (array)$stillFailing->state));

        self::assertFalse($healthy->hasMessage());
        self::assertSame(RunStatus::NeedsAttention, $failing->status);
        self::assertStringContainsString('reviews_import has not succeeded', (string)$failing->message);
        self::assertFalse($stillFailing->hasMessage());
        self::assertSame(RunStatus::StillFailing, $stillFailing->status);
        self::assertStringContainsString('reviews_import has not succeeded', $stillFailing->summary);
        self::assertSame('Working again: the cron job reviews_import.', $recovered->summary);
        self::assertStringContainsString('reviews_import has not succeeded', $failing->summary);
    }

    #[Test]
    public function aHealthCheckNeedsThePermissionsOfWhatItReads(): void
    {
        $handler = new HealthCheckHandler(new FakeHealthProbe(), new FakeClock());

        self::assertSame(
            ['Magento_Config::dev', 'Magento_Review::reviews_all'],
            $handler->getRequiredAclResources(['checks' => [
                ['type' => 'cron_job', 'job_code' => 'x', 'max_hours' => 1],
                ['type' => 'new_records', 'records' => 'reviews', 'max_hours' => 1],
            ]])
        );
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function automation(string $type, array $definition): Automation
    {
        return new Automation(
            5,
            self::ADMIN_USER_ID,
            'Sold out watch',
            $type,
            $definition,
            Schedule::fromArray(['frequency' => Schedule::EVERY_MINUTES, 'interval_minutes' => 15]),
            Recipients::fromArray([]),
            [],
            AutomationStatus::Active,
            ''
        );
    }

    /**
     * @param array<string, mixed> $state
     */
    private function withState(Automation $automation, array $state): Automation
    {
        return new Automation(
            $automation->id,
            $automation->adminUserId,
            $automation->name,
            $automation->type,
            $automation->definition,
            $automation->schedule,
            $automation->recipients,
            $state,
            $automation->status,
            ''
        );
    }
}
