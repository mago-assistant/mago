<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * A checked bulk update and the products it covers right now. The plan id binds an approval to
 * exactly these products and this change: when either differs at confirmation, the id differs.
 */
final class PreparedUpdate
{
    /**
     * @param list<int> $productIds
     * @param array<int, array<string, ?string>> $itemValues product id => values for that product only
     * @param list<string> $unmatchedSkus SKUs of the data file that are not in the catalog
     */
    public function __construct(
        public readonly ProductSelection $selection,
        public readonly ProductChange $change,
        public readonly array $productIds,
        public readonly int $matchCount,
        public readonly int $limit,
        public readonly string $planId,
        public readonly array $itemValues = [],
        public readonly array $unmatchedSkus = [],
        public readonly int $emptyRows = 0,
        public readonly string $fileName = ''
    ) {
    }

    public function isOverLimit(): bool
    {
        return $this->matchCount > $this->limit;
    }

    /**
     * @return array<string, ?string>
     */
    public function valuesFor(int $productId): array
    {
        return $this->itemValues[$productId] ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['selection' => $this->selection->toArray(), 'change' => $this->change->toArray()];
    }
}
