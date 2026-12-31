<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Automation\Handler\CategoryProductsInterface;

final class FakeCategoryProducts implements CategoryProductsInterface
{
    /**
     * @param array<int, list<int>> $productsByCategory
     */
    public function __construct(
        private readonly array $productsByCategory
    ) {
    }

    public function exists(int $categoryId): bool
    {
        return isset($this->productsByCategory[$categoryId]);
    }

    public function productIds(int $categoryId): array
    {
        return $this->productsByCategory[$categoryId] ?? [];
    }
}
