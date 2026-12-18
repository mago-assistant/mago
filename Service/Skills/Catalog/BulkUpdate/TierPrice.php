<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * One price break: from a quantity on, a fixed price or a percentage off, for a customer group
 */
final class TierPrice
{
    public const TYPE_FIXED = 'fixed';
    public const TYPE_DISCOUNT = 'discount';
    public const ALL_GROUPS = 'ALL GROUPS';
    public const ALL_WEBSITES = 0;

    public function __construct(
        public readonly float $quantity,
        public readonly float $value,
        public readonly string $type,
        public readonly string $customerGroup = self::ALL_GROUPS,
        public readonly int $websiteId = self::ALL_WEBSITES
    ) {
    }

    /**
     * @param array<string, mixed> $params qty, and price or percent_off, optionally customer_group
     * @throws BulkUpdateException
     */
    public static function fromArray(array $params): self
    {
        $quantity = (float)($params['qty'] ?? 0);
        $hasPrice = isset($params['price']) && is_numeric($params['price']);
        $hasPercent = isset($params['percent_off']) && is_numeric($params['percent_off']);

        if ($quantity <= 0) {
            throw BulkUpdateException::because('Every tier price needs a qty above 0.');
        }
        if ($hasPrice === $hasPercent) {
            throw BulkUpdateException::because('Every tier price needs either a price or a percent_off, not both.');
        }
        $value = (float)($hasPrice ? $params['price'] : $params['percent_off']);
        if ($value < 0 || (!$hasPrice && $value > 100)) {
            throw BulkUpdateException::because('A tier price must be zero or more, and percent_off at most 100.');
        }

        $group = trim((string)($params['customer_group'] ?? ''));

        return new self($quantity, round($value, 2), $hasPrice ? self::TYPE_FIXED : self::TYPE_DISCOUNT, $group === '' ? self::ALL_GROUPS : $group);
    }

    /**
     * Which price break this is: one per quantity, customer group and website
     */
    public function key(): string
    {
        return sprintf('%s|%s|%d', (string)$this->quantity, strtolower($this->customerGroup), $this->websiteId);
    }

    public function describe(): string
    {
        $quantity = rtrim(rtrim(number_format($this->quantity, 4, '.', ''), '0'), '.');
        $value = $this->type === self::TYPE_FIXED
            ? number_format($this->value, 2, '.', '')
            : rtrim(rtrim(number_format($this->value, 2, '.', ''), '0'), '.') . '% off';
        $group = strtoupper($this->customerGroup) === self::ALL_GROUPS ? '' : ' (' . $this->customerGroup . ')';

        return sprintf('%s+ at %s%s', $quantity, $value, $group);
    }

    /**
     * @return array{qty: float, price?: float, percent_off?: float, customer_group: string}
     */
    public function toArray(): array
    {
        return $this->type === self::TYPE_FIXED
            ? ['qty' => $this->quantity, 'price' => $this->value, 'customer_group' => $this->customerGroup]
            : ['qty' => $this->quantity, 'percent_off' => $this->value, 'customer_group' => $this->customerGroup];
    }
}
