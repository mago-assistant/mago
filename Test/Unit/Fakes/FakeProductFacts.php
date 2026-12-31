<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductFactsInterface;

final class FakeProductFacts implements ProductFactsInterface
{
    public function __construct(
        private readonly string $language = 'en_US'
    ) {
    }

    public function facts(int $productId, int $storeId): array
    {
        return ['name' => 'Product ' . $productId];
    }

    public function language(int $storeId): string
    {
        return $this->language;
    }
}
