<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

interface ProductSelectorInterface
{
    /**
     * The ids of the selected products, lowest first, at most $limit of them
     *
     * @return list<int>
     * @throws BulkUpdateException When a filter names an attribute that does not exist
     */
    public function select(ProductSelection $selection, int $storeId, int $limit): array;

    /**
     * @throws BulkUpdateException
     */
    public function count(ProductSelection $selection, int $storeId): int;
}
