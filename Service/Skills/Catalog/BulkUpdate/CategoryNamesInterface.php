<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

interface CategoryNamesInterface
{
    /**
     * @param list<int> $categoryIds
     * @return array<int, string> category id => its path as the admin reads it ("Gear > Watches"), in the
     *         default scope; unknown ids are left out
     */
    public function names(array $categoryIds): array;
}
