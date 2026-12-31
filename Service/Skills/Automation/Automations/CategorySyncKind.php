<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Automation\Automations;

use MagoAssistant\Mago\Service\Automation\Handler\CategorySyncHandler;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\BulkUpdateParameters;

class CategorySyncKind implements AutomationKindInterface
{
    private const SELECTION_KEYS = ['skus', 'category_ids', 'attribute_filters', 'stock_status', 'max_qty', 'top_sellers'];

    public function getType(): string
    {
        return CategorySyncHandler::TYPE;
    }

    public function getActionName(): string
    {
        return 'create_category_sync';
    }

    public function getDescription(): string
    {
        return 'Keep a category filled with exactly the products of a selection on a schedule, e.g. a Bestsellers '
            . 'category with the top 20 of the last 30 days';
    }

    public function getParameterSchema(): array
    {
        return [
            'category_id' => ['type' => 'integer', 'description' => 'The category to keep filled; find it with category_data'],
            'selection' => [
                'type' => 'object',
                'description' => 'Which products belong in it, as in product_bulk_update, e.g. {"top_sellers": {"days": 30, "limit": 20}}',
                'properties' => array_intersect_key(BulkUpdateParameters::update(), array_flip(self::SELECTION_KEYS)),
            ],
        ];
    }

    public function getSafetyLine(int $maxChangesPerRun, array $params): string
    {
        return sprintf(
            'Products in the category that are not in the selection are removed from it, and only from it. When one run '
            . 'would add or remove more than %d products, those changes wait for your approval as a background job.',
            $maxChangesPerRun
        );
    }
}
