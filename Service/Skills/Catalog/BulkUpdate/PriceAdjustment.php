<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * A price worked out per product from another price of the same product: "special_price = price
 * minus 10%", or "price = cost plus 5.00".
 */
final class PriceAdjustment
{
    public const PRICE_ATTRIBUTES = ['price', 'special_price', 'cost', 'msrp'];

    private function __construct(
        public readonly string $attribute,
        public readonly string $basedOn,
        public readonly ?float $percent,
        public readonly ?float $amount
    ) {
    }

    /**
     * @param array<string, mixed> $params
     * @throws BulkUpdateException
     */
    public static function fromArray(array $params): self
    {
        $attribute = (string)($params['attribute'] ?? '');
        $basedOn = (string)($params['based_on'] ?? $attribute);
        $percent = isset($params['percent']) && is_numeric($params['percent']) ? (float)$params['percent'] : null;
        $amount = isset($params['amount']) && is_numeric($params['amount']) ? (float)$params['amount'] : null;

        if (!in_array($attribute, self::PRICE_ATTRIBUTES, true) || !in_array($basedOn, self::PRICE_ATTRIBUTES, true)) {
            throw BulkUpdateException::because(sprintf(
                'adjust_price works on these attributes only: %s.',
                implode(', ', self::PRICE_ATTRIBUTES)
            ));
        }
        if (($percent === null) === ($amount === null)) {
            throw BulkUpdateException::because('adjust_price needs either percent or amount, not both.');
        }

        return new self($attribute, $basedOn, $percent, $amount);
    }

    /**
     * The new price, or null when the product has no base price to work from. Never below zero.
     */
    public function apply(?string $basePrice): ?string
    {
        if ($basePrice === null || $basePrice === '' || !is_numeric($basePrice)) {
            return null;
        }

        $base = (float)$basePrice;
        $price = $this->percent !== null ? $base * (1 + $this->percent / 100) : $base + (float)$this->amount;

        return number_format(max(0.0, round($price, 2)), 2, '.', '');
    }

    public function describe(): string
    {
        $change = $this->percent !== null
            ? sprintf('%+g%%', $this->percent)
            : sprintf('%+.2f', (float)$this->amount);

        return sprintf('%s = %s %s', $this->attribute, $this->basedOn, $change);
    }

    /**
     * @return array{attribute: string, based_on: string, percent: ?float, amount: ?float}
     */
    public function toArray(): array
    {
        return [
            'attribute' => $this->attribute,
            'based_on' => $this->basedOn,
            'percent' => $this->percent,
            'amount' => $this->amount,
        ];
    }
}
