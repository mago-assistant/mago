<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Automation\Automations;

use MagoAssistant\Mago\Service\Automation\Handler\ProductWatchHandler;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\BulkUpdateParameters;

class ProductWatchKind implements AutomationKindInterface
{
    private const SELECTION_KEYS = ['skus', 'category_ids', 'attribute_filters', 'stock_status', 'max_qty', 'top_sellers'];
    private const CHANGE_KEYS = ['set_values', 'adjust_price', 'categories', 'store_id'];

    public function getType(): string
    {
        return ProductWatchHandler::TYPE;
    }

    public function getActionName(): string
    {
        return 'create_product_watch';
    }

    public function getDescription(): string
    {
        return 'Watch products that match a selection and, for the ones that newly match since the last run, '
            . 'report them ("tell me when a product sells out") or change them ("disable Open Box products once sold out")';
    }

    public function getParameterSchema(): array
    {
        $parameters = BulkUpdateParameters::update();

        return [
            'selection' => [
                'type' => 'object',
                'description' => 'Which products to watch, as in product_bulk_update, e.g. {"max_qty": 0} for sold out',
                'properties' => array_intersect_key($parameters, array_flip(self::SELECTION_KEYS)),
            ],
            ProductWatchHandler::ON_MATCH => [
                'type' => 'string',
                'enum' => [ProductWatchHandler::ACTION_NOTIFY, ProductWatchHandler::ACTION_UPDATE],
                'description' => 'notify: report the products that newly match; update: change them as in "change"',
            ],
            'change' => [
                'type' => 'object',
                'description' => 'For on_match update: what to change on them, as in product_bulk_update',
                'properties' => array_intersect_key($parameters, array_flip(self::CHANGE_KEYS)),
            ],
            ProductWatchHandler::DIGEST => [
                'type' => 'string',
                'enum' => [ProductWatchHandler::DIGEST_DAILY],
                'description' => 'For on_match notify, only when the admin wants fewer messages: check as often as scheduled, '
                    . 'but report what newly matched once a day, in one message',
            ],
        ];
    }

    public function getSafetyLine(int $maxChangesPerRun, array $params): string
    {
        if (($params[ProductWatchHandler::ON_MATCH] ?? '') !== ProductWatchHandler::ACTION_UPDATE) {
            return 'It only reads data and never changes anything. The first run notes what matches already; after that '
                . 'you hear only about products that newly match.';
        }

        return sprintf(
            'Products that newly match are changed without asking again, in a background job with the old values kept. '
            . 'When one run would change more than %d products, those changes wait for your approval first.',
            $maxChangesPerRun
        );
    }
}
