<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\CategoryNamesInterface;

final class FakeCategoryNames implements CategoryNamesInterface
{
    /**
     * @param array<int, string> $names
     */
    public function __construct(
        private readonly array $names = [4 => 'Bags']
    ) {
    }

    public function names(array $categoryIds): array
    {
        return array_intersect_key($this->names, array_flip($categoryIds));
    }
}
