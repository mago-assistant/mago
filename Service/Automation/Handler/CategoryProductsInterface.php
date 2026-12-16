<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Handler;

interface CategoryProductsInterface
{
    public function exists(int $categoryId): bool;

    /**
     * @return list<int> The products assigned to the category itself, lowest id first
     */
    public function productIds(int $categoryId): array;
}
