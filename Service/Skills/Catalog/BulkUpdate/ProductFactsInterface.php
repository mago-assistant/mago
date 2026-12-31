<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

interface ProductFactsInterface
{
    /**
     * The catalog data a text about the product may be based on, as the store view shows it
     *
     * @return array<string, mixed>
     */
    public function facts(int $productId, int $storeId): array;

    /**
     * The language of the store view, e.g. "nl_NL"
     */
    public function language(int $storeId): string;
}
