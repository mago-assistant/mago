<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Api\Job\ItemOutcome;
use MagoAssistant\Mago\Api\Job\FieldChange;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\JobHandlerInterface;
use MagoAssistant\Mago\Api\Job\JobItem;

/**
 * Applies an approved bulk update to one product. The change is checked again and planned from the
 * product's data at that moment, so the change log keeps the value it really had, and a product that
 * already has the new values is skipped rather than written.
 */
class ProductUpdateJobHandler implements JobHandlerInterface
{
    public const TYPE = 'product_update';
    public const ENTITY_TYPE = 'product';

    public const ACL_PRODUCTS = 'Magento_Catalog::products';
    public const ACL_UPDATE_ATTRIBUTES = 'Magento_Catalog::update_attributes';

    /**
     * Set on a job whose products an automation chose by their sales: approving or resuming it needs
     * permission to see sales, like choosing those products yourself
     */
    public const USES_SALES_DATA = 'uses_sales_data';

    /** An item's own category change, used instead of the job's, e.g. add one product and remove another */
    public const ITEM_CATEGORIES = 'categories';

    /** In the definition of a job that undoes another: that job's id */
    public const REVERT_OF = 'revert_of';

    /** An item's own values to write, in a job that undoes another: attribute code => value before */
    public const REVERT_VALUES = 'revert_values';

    /** What the undone job wrote to the item's product, in a job that undoes another: checked before writing */
    public const REVERT_EXPECTED = 'revert_expected';

    /** The store view an item writes in, in a job that undoes another */
    public const ITEM_STORE_ID = 'store_id';

    public function __construct(
        private readonly AttributeValues $attributeValues,
        private readonly UpdatePlanner $planner,
        private readonly ProductCatalogInterface $catalog,
        private readonly TextGenerationStep $textGenerationStep,
        private readonly StoreValueClearer $storeValueClearer,
        private readonly ChangedSince $changedSince
    ) {
    }

    public function getRequiredAclResources(Job $job): array
    {
        return isset($job->definition['selection']['top_sellers']) || ($job->definition[self::USES_SALES_DATA] ?? false) === true
            ? [self::ACL_PRODUCTS, self::ACL_UPDATE_ATTRIBUTES, UpdatePreparer::ACL_SALES]
            : [self::ACL_PRODUCTS, self::ACL_UPDATE_ATTRIBUTES];
    }

    public function processItem(Job $job, JobItem $item): ItemOutcome
    {
        if (isset($job->definition[self::REVERT_OF])) {
            return $this->processRevert($job, $item);
        }

        try {
            $change = $this->change($job, $item);
        } catch (BulkUpdateException $exception) {
            return ItemOutcome::failed($exception->getMessage());
        }

        if ($change->textGeneration !== null) {
            return $this->textGenerationStep->process($job->adminUserId, $item, $change);
        }

        try {
            $itemValues = $this->attributeValues->normalise($this->itemValues($item));
        } catch (BulkUpdateException $exception) {
            return ItemOutcome::failed($exception->getMessage());
        }

        $plan = $this->planner->plan((int)$item->entityRef, $change, $itemValues);
        if ($plan->isSkipped()) {
            return $this->clearStoreValuesOnly($plan, $change);
        }

        $changes = $this->storeValueClearer->withInheritance($plan->productId, $change, $plan->changes);
        $cleared = $this->storeValueClearer->clear($plan->productId, $change, $plan);
        if ($plan->attributeWrites !== []) {
            $this->catalog->writeAttributes($plan->productId, $plan->attributeWrites, $change->storeId);
        }
        if ($plan->categoryWrite !== null) {
            $this->catalog->writeCategories($plan->productId, $plan->categoryWrite);
        }
        if ($plan->tierPriceWrite !== null) {
            $this->catalog->writeTierPrices($plan->productId, $plan->tierPriceWrite);
        }

        return ItemOutcome::applied(
            array_merge($changes, $this->storeValueClearer->changes($cleared)),
            $change->storeId,
            $this->storeValueClearer->message($cleared)
        );
    }

    /**
     * The default already has the value, but store views may still hide it with their own
     */
    private function clearStoreValuesOnly(ProductPlan $skipped, ProductChange $change): ItemOutcome
    {
        if (!$change->isClearingStoreValues || !$this->catalog->exists($skipped->productId)) {
            return ItemOutcome::skipped($skipped->skipReason);
        }

        $cleared = $this->storeValueClearer->clear($skipped->productId, $change, ProductPlan::changes($skipped->productId, [], null, []));

        return $cleared === []
            ? ItemOutcome::skipped($skipped->skipReason)
            : ItemOutcome::applied($this->storeValueClearer->changes($cleared), $change->storeId, $this->storeValueClearer->message($cleared));
    }

    /**
     * @return array<string, ?string>
     */
    /**
     * The undo job may wait days for approval: a product changed in between keeps its new value
     */
    private function isStillAsUndoneJobLeftIt(int $productId, JobItem $item): bool
    {
        $expected = $item->payload[self::REVERT_EXPECTED] ?? null;
        if (!is_array($expected)) {
            return true;
        }

        return $this->changedSince->isAsLeft(
            $productId,
            (int)($item->payload[self::ITEM_STORE_ID] ?? ProductChange::STORE_ALL),
            array_map(static fn (array $change): FieldChange => FieldChange::fromArray($change), array_values(array_filter($expected, 'is_array')))
        );
    }

    /**
     * Each item of a job that undoes another puts back its own values, in the store view it changed,
     * and its store view values: removed ones come back, pinned ones follow the default again
     */
    private function processRevert(Job $job, JobItem $item): ItemOutcome
    {
        $productId = (int)$item->entityRef;
        if (!$this->catalog->exists($productId)) {
            return ItemOutcome::skipped('The product no longer exists.');
        }
        if (!$this->isStillAsUndoneJobLeftIt($productId, $item)) {
            return ItemOutcome::skipped(sprintf(
                'Changed again after job #%d, so nothing is put back. Change it by hand if needed.',
                (int)($job->definition[self::REVERT_OF] ?? 0)
            ));
        }

        try {
            $change = $this->revertChange($item);
        } catch (BulkUpdateException $exception) {
            return ItemOutcome::failed($exception->getMessage());
        }

        $changes = [];
        $plan = $change === null ? null : $this->planner->plan($productId, $change);
        if ($change !== null && $plan !== null && !$plan->isSkipped()) {
            $changes = $this->storeValueClearer->withInheritance($productId, $change, $plan->changes);
            if ($plan->attributeWrites !== []) {
                $this->catalog->writeAttributes($productId, $plan->attributeWrites, $change->storeId);
            }
            if ($plan->categoryWrite !== null) {
                $this->catalog->writeCategories($productId, $plan->categoryWrite);
            }
        }
        $changes = array_merge($changes, $this->storeValueClearer->restore($productId, $this->storeWrites($item)));

        return $changes === []
            ? ItemOutcome::skipped('Already as it was before.')
            : ItemOutcome::applied($changes, $change->storeId ?? (int)($item->payload[self::ITEM_STORE_ID] ?? ProductChange::STORE_ALL));
    }

    /**
     * @throws BulkUpdateException
     */
    private function revertChange(JobItem $item): ?ProductChange
    {
        $values = $item->payload[self::REVERT_VALUES] ?? [];
        $categories = $item->payload[self::ITEM_CATEGORIES] ?? null;
        $hasValues = is_array($values) && $values !== [];
        if (!$hasValues && !is_array($categories)) {
            return null;
        }

        $change = ProductChange::fromParams(array_filter([
            'set_values' => $hasValues ? $values : null,
            'categories' => is_array($categories) ? $categories : null,
            'store_id' => (int)($item->payload[self::ITEM_STORE_ID] ?? ProductChange::STORE_ALL),
        ], static fn (mixed $value): bool => $value !== null));

        return $change->withValues($this->attributeValues->normalise($change->values));
    }

    /**
     * @return list<array{attribute: string, store_id: int, value: ?string}>
     */
    private function storeWrites(JobItem $item): array
    {
        $writes = $item->payload[StoreValueClearer::STORE_WRITES] ?? [];

        return is_array($writes) ? array_values(array_map(
            static fn (array $write): array => [
                'attribute' => (string)($write['attribute'] ?? ''),
                'store_id' => (int)($write['store_id'] ?? 0),
                'value' => isset($write['value']) ? (string)$write['value'] : null,
            ],
            array_filter($writes, static fn (mixed $write): bool => is_array($write) && ($write['attribute'] ?? '') !== '')
        )) : [];
    }

    private function itemValues(JobItem $item): array
    {
        $values = $item->payload['values'] ?? [];

        return is_array($values)
            ? array_map(static fn (mixed $value): ?string => $value === null ? null : (string)$value, $values)
            : [];
    }

    /**
     * @throws BulkUpdateException
     */
    private function change(Job $job, ?JobItem $item = null): ProductChange
    {
        $itemCategories = $item?->payload[self::ITEM_CATEGORIES] ?? null;
        if (is_array($itemCategories)) {
            return ProductChange::fromParams([self::ITEM_CATEGORIES => $itemCategories]);
        }

        $definition = $job->definition['change'] ?? null;
        $change = ProductChange::fromParams(is_array($definition) ? $definition : []);
        if ($change->priceAdjustment !== null) {
            $this->attributeValues->attribute($change->priceAdjustment->attribute);
        }

        return $change->withValues($this->attributeValues->normalise($change->values));
    }
}
