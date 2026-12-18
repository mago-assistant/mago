<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Handler;

use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Api\Automation\AutomationException;
use MagoAssistant\Mago\Api\Automation\AutomationHandlerInterface;
use MagoAssistant\Mago\Api\Automation\PreviewableAutomationInterface;
use MagoAssistant\Mago\Api\Automation\RunResult;
use MagoAssistant\Mago\Api\Automation\RunStatus;
use MagoAssistant\Mago\Service\Job\JobRejectedException;
use MagoAssistant\Mago\Service\Job\JobSummary;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\BulkUpdateException;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\CategoryChange;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ChangeLabels;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductChange;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductSelection;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductSelectorInterface;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductUpdateJobHandler;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\SelectionDescriber;

/**
 * Keeps a category filled with exactly the products of a selection, e.g. "Bestsellers" with the top
 * 20 of the last 30 days: products that joined the selection are added, products that left it are
 * removed. Other categories of those products are untouched. The changes run as one background job;
 * when there are more than an unattended run may make, they wait in it for an admin's approval.
 */
class CategorySyncHandler implements AutomationHandlerInterface, PreviewableAutomationInterface
{
    public const TYPE = 'category_sync';

    private const MAX_PRODUCTS = 1000;
    /** Set while the selection is empty and that was reported, so it is not reported again every run */
    private const STATE_EMPTY_SELECTION = 'empty_selection';
    private const STATE_APPROVAL_JOB = 'approval_job';
    private const ACL_CATEGORIES = 'Magento_Catalog::categories';
    private const ACL_SALES = 'Magento_Sales::sales';

    public function __construct(
        private readonly ProductSelectorInterface $selector,
        private readonly CategoryProductsInterface $categoryProducts,
        private readonly SelectionDescriber $selectionDescriber,
        private readonly ChangeLabels $labels,
        private readonly ProductTable $productTable,
        private readonly UnattendedChanges $unattendedChanges
    ) {
    }

    public function normalise(array $definition): array
    {
        $categoryId = (int)($definition['category_id'] ?? 0);
        if ($categoryId <= 0 || !$this->categoryProducts->exists($categoryId)) {
            throw AutomationException::because('Name the category to keep filled by its id; find it with category_data.');
        }

        try {
            $selection = ProductSelection::fromParams(is_array($definition['selection'] ?? null) ? $definition['selection'] : []);
            $selected = $this->selector->count($selection, 0);
        } catch (BulkUpdateException $exception) {
            throw AutomationException::because($exception->getMessage());
        }
        if ($selected > self::MAX_PRODUCTS) {
            throw AutomationException::because(sprintf(
                'This selects %s products, more than the %s a category sync can keep in a category. Ask the admin to narrow the '
                . 'selection (for example a category, a brand or top sellers) before setting it up.',
                number_format($selected),
                number_format(self::MAX_PRODUCTS)
            ));
        }

        return ['category_id' => $categoryId, 'selection' => $selection->toArray()];
    }

    public function describe(array $definition): string
    {
        try {
            $selection = $this->selectionDescriber->describe(ProductSelection::fromParams($definition['selection'] ?? []));
        } catch (BulkUpdateException) {
            return '';
        }

        return (string)__(
            'Keeps the category %1 filled with exactly %2: adds the ones that joined, removes the ones that left.',
            $this->labels->categories([(int)($definition['category_id'] ?? 0)]),
            $selection
        );
    }

    public function getRequiredAclResources(array $definition): array
    {
        return array_values(array_merge(
            [ProductUpdateJobHandler::ACL_PRODUCTS, ProductUpdateJobHandler::ACL_UPDATE_ATTRIBUTES, self::ACL_CATEGORIES],
            isset($definition['selection']['top_sellers']) ? [self::ACL_SALES] : []
        ));
    }

    public function preview(array $definition): string
    {
        [$toAdd, $toRemove, $wanted] = $this->differences($definition);
        $category = $this->labels->categories([(int)($definition['category_id'] ?? 0)]);
        if ($wanted === 0) {
            return (string)__(
                'Warning: right now no product matches the selection, so %1 would end up empty. Mago never empties a category on its own: until products match, a run changes nothing and tells you.',
                $category
            );
        }
        $line = $toRemove === []
            ? (string)__('Right now the first run would add %1 to %2 and remove none.', $this->productTable->count($toAdd), $category)
            : (string)__(
                'Warning: right now the first run would remove %1 from %2 and add %3. Only the selected products stay in it.',
                $this->productTable->count($toRemove),
                $category,
                $this->productTable->count($toAdd)
            );

        return $this->unattendedChanges->isOverLimit(count($toAdd) + count($toRemove))
            ? $line . ' ' . (string)__(
                'That is more than the %1 one run changes on its own, so the first run asks you to approve those changes as a background job first. After that it keeps the category up to date.',
                $this->unattendedChanges->limit()
            )
            : $line;
    }

    public function run(Automation $automation): RunResult
    {
        $categoryId = (int)($automation->definition['category_id'] ?? 0);
        $waitingJob = isset($automation->state[self::STATE_APPROVAL_JOB]) ? (int)$automation->state[self::STATE_APPROVAL_JOB] : null;
        if ($this->unattendedChanges->isStillWaiting($waitingJob)) {
            return new RunResult(RunStatus::NothingToDo, (string)__('Still waiting for your approval in job #%1.', $waitingJob));
        }

        $selected = $this->selector->count(ProductSelection::fromParams($automation->definition['selection'] ?? []), 0);
        if ($selected > self::MAX_PRODUCTS) {
            return $this->tooMany($automation, $selected);
        }

        [$toAdd, $toRemove, $wanted] = $this->differences($automation->definition);
        if ($wanted === 0 && $toRemove !== []) {
            return $this->wouldEmpty($automation, $toRemove);
        }
        if ($toAdd === [] && $toRemove === []) {
            return new RunResult(RunStatus::NothingToDo, (string)__('The category already holds exactly the right products.'), state: []);
        }

        $category = $this->labels->categories([$categoryId]);
        $changes = array_replace(
            array_fill_keys($toAdd, ProductChange::fromParams(['categories' => ['mode' => CategoryChange::MODE_ADD, 'category_ids' => [$categoryId]]])),
            array_fill_keys($toRemove, ProductChange::fromParams(['categories' => ['mode' => CategoryChange::MODE_REMOVE, 'category_ids' => [$categoryId]]]))
        );
        try {
            $queued = $this->unattendedChanges->queue($automation, $changes, [
                'change' => ['categories' => ['mode' => CategoryChange::MODE_ADD, 'category_ids' => [$categoryId]]],
                JobSummary::KEY => [
                    (string)__('Adds %1 to %3 and removes %2 from it.', $this->productTable->count($toAdd), $this->productTable->count($toRemove), $category),
                ],
            ]);
        } catch (JobRejectedException $exception) {
            $summary = (string)__(
                'Nothing was changed and the automation is paused: %1 To change what it selects, ask Mago in the chat. Then click Resume.',
                $exception->getMessage()
            );

            return new RunResult(RunStatus::NeedsAttention, $summary, (string)__('%1 needs you', $automation->name), $summary . "\n\n" . $this->lists($category, $toAdd, $toRemove), shouldPause: true);
        }

        if ($queued->awaitsApproval) {
            $summary = (string)__(
                'This run would add %1 to %2 and remove %3, more than the %4 changes one run makes on its own. The changes wait for your approval in job #%5.',
                $this->productTable->count($toAdd),
                $category,
                $this->productTable->count($toRemove),
                $this->unattendedChanges->limit(),
                $queued->jobId
            );

            return new RunResult(
                RunStatus::WaitingForApproval,
                $summary,
                (string)__('%1: changes wait for your approval', $automation->name),
                $summary . "\n\n" . $this->lists($category, $toAdd, $toRemove) . "\n\n"
                    . (string)__('Nothing was changed yet.'),
                jobId: $queued->jobId,
                state: [self::STATE_APPROVAL_JOB => $queued->jobId]
            );
        }

        return new RunResult(
            RunStatus::Succeeded,
            (string)__('Adding %1 and removing %2 in job #%3.', $this->productTable->count($toAdd), $this->productTable->count($toRemove), $queued->jobId),
            (string)__('%1: %2 added, %3 removed', $automation->name, count($toAdd), count($toRemove)),
            $this->lists($category, $toAdd, $toRemove) . "\n\n" . (string)__('The changes run in job #%1.', $queued->jobId),
            jobId: $queued->jobId,
            state: []
        );
    }

    /**
     * @param list<int> $toAdd
     * @param list<int> $toRemove
     */
    private function lists(string $category, array $toAdd, array $toRemove): string
    {
        return implode("\n\n", array_filter([
            $toAdd === [] ? '' : (string)__('Added to %1:', $category) . "\n\n" . $this->productTable->markdown($toAdd),
            $toRemove === [] ? '' : (string)__('Removed from %1:', $category) . "\n\n" . $this->productTable->markdown($toRemove),
        ]));
    }

    /**
     * The products to add to the category and to remove from it, right now, and how many the
     * selection holds
     *
     * @param array<string, mixed> $definition
     * @return array{0: list<int>, 1: list<int>, 2: int}
     */
    private function differences(array $definition): array
    {
        $wanted = $this->selector->select(ProductSelection::fromParams($definition['selection'] ?? []), 0, self::MAX_PRODUCTS);
        $current = $this->categoryProducts->productIds((int)($definition['category_id'] ?? 0));

        return [array_values(array_diff($wanted, $current)), array_values(array_diff($current, $wanted)), count($wanted)];
    }

    /**
     * Part of a selection would make the category hold an arbitrary part of what is wanted and
     * remove the rest: nothing changes, and the automation pauses until the selection is narrowed
     */
    private function tooMany(Automation $automation, int $selected): RunResult
    {
        $summary = (string)__(
            'The selection holds %1 products, more than the %2 a category sync keeps in a category. Nothing was changed and the automation is paused. Ask Mago in the chat to narrow what it selects, then click Resume.',
            number_format($selected),
            number_format(self::MAX_PRODUCTS)
        );

        return new RunResult(RunStatus::NeedsAttention, $summary, (string)__('%1 needs you', $automation->name), $summary, shouldPause: true);
    }

    /**
     * An empty selection (no sales yet, a filter that no longer matches) would empty the category the
     * shop shows. That is never done unattended: nothing changes, and the admin hears it once.
     *
     * @param list<int> $current
     */
    private function wouldEmpty(Automation $automation, array $current): RunResult
    {
        $category = $this->labels->categories([(int)($automation->definition['category_id'] ?? 0)]);
        $summary = (string)__(
            'No product matches the selection right now, so %1 would end up empty. Nothing was changed. If it should be empty, remove its %2 by hand; otherwise ask Mago in the chat to change what it selects.',
            $category,
            $this->productTable->count($current)
        );
        if (($automation->state[self::STATE_EMPTY_SELECTION] ?? false) === true) {
            return new RunResult(RunStatus::StillFailing, $summary, state: [self::STATE_EMPTY_SELECTION => true]);
        }

        return new RunResult(
            RunStatus::NeedsAttention,
            $summary,
            (string)__('%1: nothing matches, the category was left as it is', $automation->name),
            $summary,
            state: [self::STATE_EMPTY_SELECTION => true]
        );
    }
}
