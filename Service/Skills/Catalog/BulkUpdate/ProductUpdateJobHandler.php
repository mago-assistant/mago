<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Api\Job\ItemOutcome;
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

    public function __construct(
        private readonly AttributeValues $attributeValues,
        private readonly UpdatePlanner $planner,
        private readonly ProductCatalogInterface $catalog,
        private readonly TextGenerationStep $textGenerationStep,
        private readonly StoreValueClearer $storeValueClearer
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
