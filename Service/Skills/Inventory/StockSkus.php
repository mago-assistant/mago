<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Inventory;

use MagoAssistant\Mago\Api\Tool\ToolError;

/**
 * The SKUs of a stock_level or stock_level_msi call, read once: "skus" for several products, "sku"
 * for one. Magento matches SKUs case-insensitively, so repeats that differ only in case count once.
 */
final readonly class StockSkus
{
    public const MAX_SKUS = 50;

    /**
     * @param list<string> $skus
     */
    private function __construct(public array $skus)
    {
    }

    /**
     * @param array<array-key, mixed> $params
     */
    public static function fromParams(array $params): self
    {
        $unique = [];
        foreach ([...self::rawSkus($params['sku'] ?? null), ...self::rawSkus($params['skus'] ?? null)] as $sku) {
            $sku = trim($sku);
            if ($sku !== '') {
                $unique[self::key($sku)] ??= $sku;
            }
        }

        return new self(array_values($unique));
    }

    public function findRefusal(): ?ToolError
    {
        return match (true) {
            $this->skus === [] => ToolError::MissingSku,
            count($this->skus) > self::MAX_SKUS => ToolError::TooManySkus,
            default => null,
        };
    }

    /**
     * An unknown SKU is an answer, not a failure: as an "error" the row would lose the SKU it is about.
     *
     * @return array{sku: string, found: false}
     */
    public static function notFoundRow(string $sku): array
    {
        return ['sku' => $sku, 'found' => false];
    }

    public static function key(string $sku): string
    {
        return mb_strtolower(trim($sku));
    }

    /**
     * @return array<string, mixed>
     */
    public static function parameterSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'skus' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'maxItems' => self::MAX_SKUS,
                    'description' => 'Exact product SKUs, e.g. ["24-MB01", "24-MB04"], up to ' . self::MAX_SKUS
                        . '. Put every product the admin asks about into this one list.',
                ],
                'sku' => [
                    'type' => 'string',
                    'description' => 'One exact product SKU, the same as skus with one entry.',
                ],
            ],
        ];
    }

    /**
     * @return list<string>
     */
    private static function rawSkus(mixed $value): array
    {
        return match (true) {
            is_array($value) => array_values(array_map(
                static fn (mixed $sku): string => (string)$sku,
                array_filter($value, is_scalar(...))
            )),
            is_scalar($value) => [(string)$value],
            default => [],
        };
    }
}
