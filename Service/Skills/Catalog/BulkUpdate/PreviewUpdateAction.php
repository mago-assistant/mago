<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Api\Skill\ActionInterface;
use MagoAssistant\Mago\Service\Privacy\PiiClass;

/**
 * Shows what a bulk update would do without changing anything: how many products it covers and a
 * sample of their values before and after. Its plan_id is what queue_update needs.
 */
class PreviewUpdateAction implements ActionInterface
{
    public function __construct(
        private readonly UpdatePreparer $preparer,
        private readonly PreviewSample $sample,
        private readonly TextJobPlanner $textJobPlanner,
        private readonly ChangeDescriber $describer,
        private readonly StoreValuesInterface $storeValues,
        private readonly TextDryRun $dryRun
    ) {
    }

    public function getName(): string
    {
        return 'preview_update';
    }

    public function getDescription(): string
    {
        return 'Preview a bulk update: the number of matching products and a sample with values before and after. '
            . 'Changes nothing. Returns the plan_id that queue_update needs';
    }

    public function getParameterSchema(): array
    {
        return BulkUpdateParameters::update();
    }

    public function getAclResource(): ?string
    {
        return ProductUpdateJobHandler::ACL_PRODUCTS;
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function getFieldClassification(): array
    {
        return [
            'error' => [PiiClass::PUBLIC],
            'product_count' => [PiiClass::PUBLIC],
            'limit' => [PiiClass::PUBLIC],
            'plan_id' => [PiiClass::PUBLIC],
            'change' => [PiiClass::PUBLIC],
            'store_id' => [PiiClass::PUBLIC],
            'sample' => [PiiClass::PUBLIC],
            'sku' => [PiiClass::PUBLIC],
            'name' => [PiiClass::PUBLIC],
            'changes' => [PiiClass::PUBLIC],
            'field' => [PiiClass::PUBLIC],
            'old' => [PiiClass::PUBLIC],
            'new' => [PiiClass::PUBLIC],
            'skipped' => [PiiClass::PUBLIC],
            'note' => [PiiClass::PUBLIC],
            'file_skus_not_in_catalog' => [PiiClass::PUBLIC],
            'file_skus_not_in_catalog_count' => [PiiClass::PUBLIC],
            'file_rows_without_value' => [PiiClass::PUBLIC],
            'ai_writing' => [PiiClass::PUBLIC],
            'store_view_values' => [PiiClass::PUBLIC],
            'store_view' => [PiiClass::PUBLIC],
            'attribute' => [PiiClass::PUBLIC],
            'products' => [PiiClass::PUBLIC],
            'store_view_values_note' => [PiiClass::PUBLIC],
            'store_view_values_of_sample' => [PiiClass::PUBLIC],
            'dry_run' => [PiiClass::PUBLIC],
            'value' => [PiiClass::PUBLIC],
        ];
    }

    public function getInstructions(): string
    {
        return 'Tell the admin how many products match and show the sample as a short table of SKU, before and '
            . 'after, with the values as the sample gives them (names, not ids); where a change has "change", show that '
            . 'instead of before and after (e.g. "added to Gear > Bags"). Name categories, never their ids. Mention the store scope. For generate_text, show the dry run: the real texts in sample, in full, and the ai_writing lines (count, estimate, review). Ask whether the texts are right or the instructions should change (a new preview writes new examples) before proposing queue_update. For a data file, say how many of its SKUs are not in the catalog and how many rows had no value. If the selection is over the limit, ask them to narrow it, and mention that an admin can raise the limit in the configuration (path in the error). Then '
            . 'propose queue_update with the same parameters and the plan_id; the admin confirms on a card.';
    }

    /**
     * @return list<array{store_view: string, attribute: string, products: int}>
     */
    private function storeViewValues(PreparedUpdate $update): array
    {
        return $update->change->storeId === ProductChange::STORE_ALL
            ? $this->storeValues->overrides($update->productIds, $update->change->attributeCodes())
            : [];
    }

    public function execute(array $params, int $adminUserId): array
    {
        try {
            $update = $this->preparer->prepare($params, $adminUserId);
            $textPlan = $update->isOverLimit() ? null : $this->textJobPlanner->plan($update);
            $dryRun = $textPlan === null ? [] : $this->dryRun->run($update, $adminUserId);
        } catch (BulkUpdateException $exception) {
            return ['error' => $exception->getMessage()];
        }

        if ($update->isOverLimit()) {
            return [
                'error' => sprintf(
                    '%d products match, more than the limit of %d per bulk update. Narrow the selection, or raise the limit under '
                    . 'Stores > Configuration > Mago Assistant > General > Background Jobs.',
                    $update->matchCount,
                    $update->limit
                ),
                'product_count' => $update->matchCount,
                'limit' => $update->limit,
            ];
        }

        return array_filter([
            'product_count' => $update->matchCount,
            'limit' => $update->limit,
            'plan_id' => $update->planId,
            'change' => $this->describer->describe(ProductChange::fromParams($params), $update->fileName),
            'store_id' => $update->change->storeId,
            'sample' => $this->sample->rows($update),
            'note' => $update->change->storeId === ProductChange::STORE_ALL
                ? 'Values change in the default scope, for all store views that do not override them.'
                : 'Values change in store view ' . $update->change->storeId . ' only, where the attribute allows it.',
            'file_skus_not_in_catalog_count' => $update->change->fileValues === null ? null : count($update->unmatchedSkus),
            'file_skus_not_in_catalog' => array_slice($update->unmatchedSkus, 0, PreviewSample::SIZE * 2),
            'file_rows_without_value' => $update->change->fileValues === null ? null : $update->emptyRows,
            'ai_writing' => $textPlan?->lines(),
            'dry_run' => $dryRun === [] ? null : sprintf(
                'Dry run: the AI wrote the texts of %d products in sample for real. Nothing is saved. The job saves these '
                . 'same texts for them and writes the others the same way. Show these texts to the admin and ask whether '
                . 'they are right before calling queue_update, also when the admin already said to go ahead: they have not '
                . 'seen the texts yet.',
                count($dryRun)
            ),
            'store_view_values' => $this->storeViewValues($update),
            'store_view_values_of_sample' => $this->storeViewValues($update) === [] ? null : $this->sample->storeViewValues($update),
            'store_view_values_note' => $this->storeViewValues($update) === [] ? null : ($update->change->isClearingStoreValues
                ? 'These store view values are removed, so the new value shows there too.'
                : 'These products keep their own value in these store views, so the change does not show there. Name them '
                    . 'to the admin and ask whether those should get the new value too (queue again with clear_store_values: true) '
                    . 'or keep their own. Do this before proposing queue_update. store_view_values_of_sample says what the '
                    . 'sample products hold there now: name those values, and do not guess the value of other products. '
                    . 'A store view value stays after the change unless clear_store_values is used.'),
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }
}
