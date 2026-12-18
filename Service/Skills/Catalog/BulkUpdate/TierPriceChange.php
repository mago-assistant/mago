<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * What to do with the price breaks of each product: replace them all, add to them (a break for the
 * same quantity and group is overwritten), or remove them all
 */
final class TierPriceChange
{
    public const MODE_REPLACE = 'replace';
    public const MODE_ADD = 'add';
    public const MODE_REMOVE_ALL = 'remove_all';

    private const MAX_PRICES = 20;

    /**
     * @param list<TierPrice> $prices
     */
    private function __construct(
        public readonly string $mode,
        public readonly array $prices
    ) {
    }

    /**
     * @param array<string, mixed> $params
     * @throws BulkUpdateException
     */
    public static function fromArray(array $params): self
    {
        $mode = (string)($params['mode'] ?? self::MODE_REPLACE);
        if (!in_array($mode, [self::MODE_REPLACE, self::MODE_ADD, self::MODE_REMOVE_ALL], true)) {
            throw BulkUpdateException::because('tier_prices.mode must be "replace", "add" or "remove_all".');
        }

        $prices = $mode === self::MODE_REMOVE_ALL ? [] : array_values(array_map(
            static fn (mixed $price): TierPrice => TierPrice::fromArray(is_array($price) ? $price : []),
            (array)($params['prices'] ?? [])
        ));
        if ($mode !== self::MODE_REMOVE_ALL && ($prices === [] || count($prices) > self::MAX_PRICES)) {
            throw BulkUpdateException::because(sprintf('tier_prices.prices takes between 1 and %d price breaks.', self::MAX_PRICES));
        }

        return new self($mode, $prices);
    }

    /**
     * @param list<TierPrice> $current
     * @return list<TierPrice>
     */
    public function apply(array $current): array
    {
        $byKey = static fn (array $prices): array => array_combine(
            array_map(static fn (TierPrice $price): string => $price->key(), $prices),
            $prices
        );
        $result = match ($this->mode) {
            self::MODE_REMOVE_ALL => [],
            self::MODE_REPLACE => $byKey($this->prices),
            default => array_replace($byKey($current), $byKey($this->prices)),
        };
        usort($result, static fn (TierPrice $a, TierPrice $b): int => [$a->customerGroup, $a->quantity] <=> [$b->customerGroup, $b->quantity]);

        return array_values($result);
    }

    /**
     * @param list<TierPrice> $prices
     */
    public static function summary(array $prices): ?string
    {
        return $prices === [] ? null : implode('; ', array_map(static fn (TierPrice $price): string => $price->describe(), $prices));
    }

    public function describe(): string
    {
        return match ($this->mode) {
            self::MODE_REMOVE_ALL => (string)__('Tier prices: remove all'),
            self::MODE_ADD => (string)__('Tier prices: add %1', (string)self::summary($this->prices)),
            default => (string)__('Tier prices: replace with %1', (string)self::summary($this->prices)),
        };
    }

    /**
     * @return array{mode: string, prices: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return ['mode' => $this->mode, 'prices' => array_map(static fn (TierPrice $price): array => $price->toArray(), $this->prices)];
    }
}
