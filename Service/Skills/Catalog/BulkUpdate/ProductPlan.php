<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Api\Job\FieldChange;

/**
 * What a bulk update would do to one product right now: the values to write, and each change with
 * the value before and after. A product that needs no change, or cannot take it, has a skip reason.
 */
final class ProductPlan
{
    /**
     * @param array<string, ?string> $attributeWrites
     * @param list<int>|null $categoryWrite
     * @param list<FieldChange> $changes
     * @param list<TierPrice>|null $tierPriceWrite
     */
    private function __construct(
        public readonly int $productId,
        public readonly array $attributeWrites,
        public readonly ?array $categoryWrite,
        public readonly array $changes,
        public readonly string $skipReason,
        public readonly ?array $tierPriceWrite = null
    ) {
    }

    /**
     * @param array<string, ?string> $attributeWrites
     * @param list<int>|null $categoryWrite
     * @param list<FieldChange> $changes
     * @param list<TierPrice>|null $tierPriceWrite
     */
    public static function changes(int $productId, array $attributeWrites, ?array $categoryWrite, array $changes, ?array $tierPriceWrite = null): self
    {
        return $changes === []
            ? self::skip($productId, 'Already has the new values.')
            : new self($productId, $attributeWrites, $categoryWrite, $changes, '', $tierPriceWrite);
    }

    public static function skip(int $productId, string $reason): self
    {
        return new self($productId, [], null, [], $reason);
    }

    public function isSkipped(): bool
    {
        return $this->skipReason !== '';
    }
}
