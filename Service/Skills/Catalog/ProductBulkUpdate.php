<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog;

use MagoAssistant\Mago\Api\Tool\PresentableToolInterface;
use MagoAssistant\Mago\Service\Skills\AbstractSkill;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductUpdateJobHandler;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\QueueUpdateAction;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\TextDryRun;

class ProductBulkUpdate extends AbstractSkill implements PresentableToolInterface
{
    private const ACTION_PREVIEW = 'preview_update';

    public function getName(): string
    {
        return 'product_bulk_update';
    }

    protected function getBaseDescription(): string
    {
        return 'Change many products at once in the background: status, visibility, prices, special prices with '
            . 'dates, cost, any other attribute, or categories, for products selected by SKU, category, attribute, '
            . 'stock or sales. Also per-product values from an attached CSV, and texts written by AI per product.';
    }

    public function getDisplayName(): string
    {
        return (string)__('Product bulk update');
    }

    /**
     * A text preview has the AI write real example texts, which takes a minute or more: the status line
     * says so, instead of only the tool's name
     */
    public function getStatusMessage(string $action, array $input): ?string
    {
        if ($action !== self::ACTION_PREVIEW) {
            return null;
        }

        return is_array($input['generate_text'] ?? null)
            ? (string)__('Writing %1 sample texts with AI; this can take a minute…', TextDryRun::SIZE)
            : (string)__('Preparing a preview…');
    }

    public function getMagentoAcl(array $input = []): string
    {
        return ProductUpdateJobHandler::ACL_PRODUCTS;
    }

    protected function getBaseInstructions(): string
    {
        return 'Always call preview_update first and show the admin the count and the sample. Then propose '
            . 'queue_update with exactly the same parameters, the plan_id from the preview and a short title; the '
            . 'admin approves it on a card and it runs in the background. Never queue without a preview, and never '
            . 'change the parameters between preview and queue. For a percentage discount use adjust_price, for '
            . 'a sale period add special_from_date and special_to_date to set_values. Ask which store view when '
            . 'the request names one; otherwise use store_id 0 and say the change applies to all store views. '
            . 'For texts such as meta descriptions, use generate_text with the merchant\'s instructions; do not write the '
            . 'texts yourself. A "[Data file #...]" in a message is a CSV the admin attached: use values_from_file '
            . 'with its column names, never copy values from it. '
            . 'Look up category ids with category_data and SKUs with product_data; never guess them. Updates of '
            . QueueUpdateAction::LARGE_UPDATE . ' or more products are large: say so.';
    }
}
