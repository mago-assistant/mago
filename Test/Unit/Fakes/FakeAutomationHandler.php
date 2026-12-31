<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Api\Automation\AutomationHandlerInterface;
use MagoAssistant\Mago\Api\Automation\RunResult;
use MagoAssistant\Mago\Api\Automation\RunStatus;
use MagoAssistant\Mago\Service\Acl\ActingAdmin;

/**
 * Answers every run with the same result, and records who it ran as
 */
final class FakeAutomationHandler implements AutomationHandlerInterface
{
    /** @var list<?int> */
    private array $actingAdmins = [];

    private ?\Throwable $exception = null;

    /** @var callable|null */
    private $onRun = null;

    /**
     * @param list<string> $resources
     */
    public function __construct(
        private readonly ActingAdmin $actingAdmin,
        private RunResult $result = new RunResult(RunStatus::Succeeded, 'Found 2 products.', 'Sold out today', 'Two products sold out.'),
        private readonly array $resources = ['Magento_Catalog::products']
    ) {
    }

    /**
     * Something that happens while a run is in progress, e.g. an admin pausing another automation
     */
    public function whileRunning(callable $onRun): self
    {
        $this->onRun = $onRun;

        return $this;
    }

    public function givenRunThrows(\Throwable $exception): self
    {
        $this->exception = $exception;

        return $this;
    }

    public function normalise(array $definition): array
    {
        return $definition;
    }

    public function describe(array $definition): string
    {
        return 'Checks something';
    }

    public function getRequiredAclResources(array $definition): array
    {
        return $this->resources;
    }

    public function run(Automation $automation): RunResult
    {
        $this->actingAdmins[] = $this->actingAdmin->adminUserId();
        if ($this->onRun !== null) {
            ($this->onRun)();
            $this->onRun = null;
        }
        if ($this->exception !== null) {
            throw $this->exception;
        }

        return $this->result;
    }

    /**
     * @return list<?int>
     */
    public function actingAdmins(): array
    {
        return $this->actingAdmins;
    }
}
