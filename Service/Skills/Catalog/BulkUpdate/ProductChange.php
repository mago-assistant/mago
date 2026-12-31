<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * What a bulk update does to each selected product, in one store scope: fixed attribute values, a
 * price worked out from another price, and/or a category change. Values are as the model gave them;
 * AttributeValues normalises and checks them before anything is planned.
 */
final class ProductChange
{
    public const STORE_ALL = 0;

    /**
     * @param array<string, ?string> $values attribute code => value, null clears it
     */
    private function __construct(
        public readonly array $values,
        public readonly ?PriceAdjustment $priceAdjustment,
        public readonly ?CategoryChange $categoryChange,
        public readonly int $storeId,
        public readonly ?FileValues $fileValues = null,
        public readonly ?TextGeneration $textGeneration = null,
        public readonly ?TierPriceChange $tierPriceChange = null,
        public readonly bool $isClearingStoreValues = false
    ) {
    }

    /**
     * @param array<string, mixed> $params
     * @throws BulkUpdateException
     */
    public static function fromParams(array $params): self
    {
        $change = new self(
            self::values($params['set_values'] ?? []),
            is_array($params['adjust_price'] ?? null) ? PriceAdjustment::fromArray($params['adjust_price']) : null,
            is_array($params['categories'] ?? null) ? CategoryChange::fromArray($params['categories']) : null,
            max(self::STORE_ALL, (int)($params['store_id'] ?? self::STORE_ALL)),
            is_array($params['values_from_file'] ?? null) ? FileValues::fromArray($params['values_from_file']) : null,
            is_array($params['generate_text'] ?? null) ? TextGeneration::fromArray($params['generate_text']) : null,
            is_array($params['tier_prices'] ?? null) ? TierPriceChange::fromArray($params['tier_prices']) : null,
            ($params['clear_store_values'] ?? false) === true
        );
        if ($change->isClearingStoreValues && $change->storeId !== self::STORE_ALL) {
            throw BulkUpdateException::because('clear_store_values only goes with store_id 0: it removes the store view values that hide the default.');
        }

        $hasOtherChanges = $change->values !== [] || $change->priceAdjustment !== null
            || $change->categoryChange !== null || $change->fileValues !== null || $change->tierPriceChange !== null;
        if (!$hasOtherChanges && $change->textGeneration === null) {
            throw BulkUpdateException::because('Say what to change: set_values, adjust_price, categories, tier_prices, values_from_file or generate_text.');
        }
        if ($hasOtherChanges && $change->textGeneration !== null) {
            throw BulkUpdateException::because('generate_text runs as a job of its own: leave out the other changes.');
        }
        $fileAttribute = $change->fileValues?->attribute;
        if ($fileAttribute !== null && (array_key_exists($fileAttribute, $change->values) || $fileAttribute === $change->priceAdjustment?->attribute)) {
            throw BulkUpdateException::because(sprintf('%s comes from the data file and cannot also be set here.', $fileAttribute));
        }
        if ($change->priceAdjustment !== null && array_key_exists($change->priceAdjustment->attribute, $change->values)) {
            throw BulkUpdateException::because(sprintf(
                '%s is both set and adjusted. Pick one.',
                $change->priceAdjustment->attribute
            ));
        }

        return $change;
    }

    /**
     * @param array<string, ?string> $values
     */
    public function withValues(array $values): self
    {
        return new self(
            $values,
            $this->priceAdjustment,
            $this->categoryChange,
            $this->storeId,
            $this->fileValues,
            $this->textGeneration,
            $this->tierPriceChange,
            $this->isClearingStoreValues
        );
    }

    /**
     * Every attribute this change writes
     *
     * @return list<string>
     */
    public function attributeCodes(): array
    {
        return array_values(array_unique(array_merge(
            array_keys($this->values),
            $this->priceAdjustment === null ? [] : [$this->priceAdjustment->attribute],
            $this->fileValues === null ? [] : [$this->fileValues->attribute],
            $this->textGeneration === null ? [] : [$this->textGeneration->attribute]
        )));
    }

    /**
     * The change in one line: "status = Disabled; special_price = price -10%; categories: add 12"
     */
    public function describe(): string
    {
        return implode('; ', array_filter(array_merge(
            array_map(
                static fn (string $code, ?string $value): string => sprintf('%s = %s', $code, $value ?? '(empty)'),
                array_keys($this->values),
                array_values($this->values)
            ),
            [
                $this->priceAdjustment?->describe(),
                $this->fileValues?->describe(),
                $this->textGeneration?->describe(),
                $this->tierPriceChange?->describe(),
                $this->categoryChange === null ? null : sprintf(
                    'categories: %s %s',
                    $this->categoryChange->mode,
                    implode(', ', $this->categoryChange->categoryIds)
                ),
                $this->isClearingStoreValues ? 'store view values that hide it are removed' : null,
            ]
        )));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'set_values' => $this->values,
            'adjust_price' => $this->priceAdjustment?->toArray(),
            'categories' => $this->categoryChange?->toArray(),
            'values_from_file' => $this->fileValues?->toArray(),
            'generate_text' => $this->textGeneration?->toArray(),
            'tier_prices' => $this->tierPriceChange?->toArray(),
            'store_id' => $this->storeId,
            'clear_store_values' => $this->isClearingStoreValues ? true : null,
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /**
     * @return array<string, ?string>
     * @throws BulkUpdateException
     */
    private static function values(mixed $values): array
    {
        if (!is_array($values)) {
            throw BulkUpdateException::because('set_values must be an object of attribute code => value.');
        }

        $normalised = [];
        foreach ($values as $code => $value) {
            if (!is_string($code) || $code === '' || (!is_scalar($value) && $value !== null)) {
                throw BulkUpdateException::because('set_values must be an object of attribute code => value.');
            }
            $normalised[$code] = $value === null ? null : (string)$value;
        }
        ksort($normalised);

        return $normalised;
    }
}
