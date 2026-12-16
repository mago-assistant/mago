<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Handler;

use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Api\Job\FieldChange;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Api\Job\NewJob;
use MagoAssistant\Mago\Api\Job\NewJobItem;
use MagoAssistant\Mago\Model\Config\AutomationsConfig;
use MagoAssistant\Mago\Model\Job\JobItemRepository;
use MagoAssistant\Mago\Model\Job\JobItemRepositoryInterface;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;
use MagoAssistant\Mago\Service\Job\JobRejectedException;
use MagoAssistant\Mago\Service\Job\JobScheduler;
use MagoAssistant\Mago\Service\Job\JobSummary;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductCatalogInterface;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductChange;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductUpdateJobHandler;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\UpdatePlanner;

/**
 * Queues the product changes of an automation run as a background job. Within the limit of one
 * unattended run the job just runs; above it, every change waits for an admin to approve it on the
 * job page, so a large first sync or a failed import never changes products unseen.
 */
class UnattendedChanges
{
    /** The automation that started a job, kept in its definition so its page can say so */
    public const ORIGIN = 'automation';

    public function __construct(
        private readonly JobScheduler $jobScheduler,
        private readonly JobRepositoryInterface $jobs,
        private readonly JobItemRepositoryInterface $items,
        private readonly UpdatePlanner $planner,
        private readonly ProductCatalogInterface $catalog,
        private readonly AutomationsConfig $config
    ) {
    }

    public function isOverLimit(int $count): bool
    {
        return $count > $this->config->maxChangesPerRun();
    }

    public function limit(): int
    {
        return $this->config->maxChangesPerRun();
    }

    /**
     * @param array<int, ProductChange> $changes product id => its change
     * @param array<string, mixed> $definition the job's definition, with its change and summary
     * @throws JobRejectedException When even a job waiting for approval would be too large
     */
    public function queue(Automation $automation, array $changes, array $definition): QueuedChanges
    {
        $awaitsApproval = $this->isOverLimit(count($changes));
        $labels = $this->catalog->labels(array_keys($changes));
        $items = [];
        foreach ($changes as $productId => $change) {
            $payload = $change->categoryChange !== null && $definition['change'] !== $change->toArray()
                ? [ProductUpdateJobHandler::ITEM_CATEGORIES => $change->categoryChange->toArray()]
                : [];
            if ($awaitsApproval) {
                $payload[JobItemRepository::PROPOSED_CHANGES] = array_map(
                    static fn (FieldChange $fieldChange): array => $fieldChange->toArray(),
                    $this->planner->plan($productId, $change)->changes
                );
            }
            $items[] = new NewJobItem(ProductUpdateJobHandler::ENTITY_TYPE, (string)$productId, $payload, $labels[$productId]['sku'] ?? '');
        }

        $jobId = $this->jobScheduler->queue(new NewJob(
            ProductUpdateJobHandler::TYPE,
            $automation->adminUserId,
            (string)__('%1 (automation #%2)', $automation->name, $automation->id),
            $definition + array_filter([
                self::ORIGIN => ['id' => $automation->id, 'name' => $automation->name],
                ProductUpdateJobHandler::USES_SALES_DATA => isset($automation->definition['selection']['top_sellers']),
            ]),
            $items,
            null,
            null,
            null,
            $awaitsApproval
        ));

        return new QueuedChanges($jobId, $awaitsApproval);
    }

    /**
     * Whether an earlier run's job still waits for the admin, so a new run should not pile on
     */
    public function isStillWaiting(?int $jobId): bool
    {
        return $jobId !== null
            && $this->jobs->getById($jobId)?->status === JobStatus::Paused
            && ($this->items->countByStatus($jobId)[ItemStatus::Proposed->value] ?? 0) > 0;
    }

    /**
     * @param list<string> $lines
     * @return array<string, mixed>
     */
    public static function definition(ProductChange $change, array $lines): array
    {
        return ['change' => $change->toArray(), JobSummary::KEY => $lines];
    }
}
