<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Api\Job\FieldChange;
use MagoAssistant\Mago\Api\Job\ItemOutcome;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\JobHandlerInterface;
use MagoAssistant\Mago\Api\Job\JobItem;
use MagoAssistant\Mago\Service\Acl\ActingAdmin;

/**
 * Applies every item by default. Items can be made to fail or throw by their entity ref. Records
 * which items it processed and which admin was acting while it did.
 */
final class FakeJobHandler implements JobHandlerInterface
{
    /** @var list<string> */
    private array $processed = [];

    /** @var list<?int> */
    private array $actingAdmins = [];

    /** @var array<string, string> */
    private array $failures = [];

    /** @var array<string, \Throwable> */
    private array $exceptions = [];

    /** @var null|callable(JobItem): void */
    private $onProcess = null;

    private int $aiTokensPerItem = 0;

    private bool $isProposing = false;

    /**
     * @param list<string> $requiredResources
     */
    public function __construct(
        private readonly ActingAdmin $actingAdmin,
        private readonly array $requiredResources = ['Magento_Catalog::products']
    ) {
    }

    public function givenItemFails(string $entityRef, string $message): self
    {
        $this->failures[$entityRef] = $message;

        return $this;
    }

    public function usingAiTokensPerItem(int $tokens): self
    {
        $this->aiTokensPerItem = $tokens;

        return $this;
    }

    /**
     * Items without a proposal on them get one; items that carry an approved proposal are applied
     */
    public function proposing(): self
    {
        $this->isProposing = true;

        return $this;
    }

    public function givenItemThrows(string $entityRef, \Throwable $exception): self
    {
        $this->exceptions[$entityRef] = $exception;

        return $this;
    }

    /**
     * @param callable(JobItem): void $onProcess
     */
    public function whileProcessing(callable $onProcess): self
    {
        $this->onProcess = $onProcess;

        return $this;
    }

    public function getRequiredAclResources(Job $job): array
    {
        return $this->requiredResources;
    }

    public function processItem(Job $job, JobItem $item): ItemOutcome
    {
        $this->processed[] = $item->entityRef;
        $this->actingAdmins[] = $this->actingAdmin->adminUserId();
        if ($this->onProcess !== null) {
            ($this->onProcess)($item);
        }

        if (isset($this->exceptions[$item->entityRef])) {
            throw $this->exceptions[$item->entityRef];
        }
        if (isset($this->failures[$item->entityRef])) {
            return ItemOutcome::failed($this->failures[$item->entityRef])->withAiTokens($this->aiTokensPerItem);
        }
        if ($this->isProposing && !isset($item->payload['proposal'])) {
            return ItemOutcome::proposed([new FieldChange('meta_title', null, 'Title ' . $item->entityRef)])
                ->withAiTokens($this->aiTokensPerItem);
        }

        return ItemOutcome::applied([new FieldChange('status', '1', '2')])->withAiTokens($this->aiTokensPerItem);
    }

    /**
     * @return list<string>
     */
    public function processed(): array
    {
        return $this->processed;
    }

    /**
     * @return list<?int>
     */
    public function actingAdmins(): array
    {
        return $this->actingAdmins;
    }
}
