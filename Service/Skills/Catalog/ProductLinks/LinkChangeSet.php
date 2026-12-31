<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\ProductLinks;

/**
 * The writes one call makes, worked out from the current links; the confirmation card describes it
 * and the save writes it. "skipped" holds what was asked for but needs no write: a link
 * that already exists when adding, or one that does not exist when removing.
 */
final readonly class LinkChangeSet
{
    /**
     * @param list<ProductLink> $saves
     * @param list<ProductLink> $deletes
     * @param list<ProductLink> $skipped
     */
    public function __construct(
        public LinkType $type,
        public array $saves = [],
        public array $deletes = [],
        public array $skipped = []
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->saves === [] && $this->deletes === [];
    }

    public function changeCount(): int
    {
        return count($this->saves) + count($this->deletes);
    }

    /**
     * The links of the given type from the given products once these changes are written, per
     * product by position like the gateway returns them
     *
     * @param list<ProductLink> $links Their links before
     * @param list<string> $productSkus
     * @return list<ProductLink>
     */
    public function appliedTo(array $links, array $productSkus, LinkType $type): array
    {
        if ($type !== $this->type) {
            return $links;
        }

        $order = array_flip(array_map(CatalogProducts::key(...), $productSkus));
        $after = [];
        foreach ([...$links, ...$this->saves] as $link) {
            if (isset($order[CatalogProducts::key($link->productSku)])) {
                $after[$link->pairKey()] = $link;
            }
        }
        foreach ($this->deletes as $link) {
            unset($after[$link->pairKey()]);
        }
        usort($after, static fn (ProductLink $a, ProductLink $b): int => [
            $order[CatalogProducts::key($a->productSku)], $a->position,
        ] <=> [
            $order[CatalogProducts::key($b->productSku)], $b->position,
        ]);

        return $after;
    }

    /**
     * Compare the actual writes, independent of fetch order, display labels and skipped pairs.
     * Encode each tuple before sorting so even numeric or delimiter-containing SKUs stay distinct.
     */
    public function fingerprint(string $action): string
    {
        $rows = [];
        foreach (['save' => $this->saves, 'delete' => $this->deletes] as $operation => $links) {
            foreach ($links as $link) {
                $rows[] = json_encode([
                    $operation, $link->productSku, $link->type->value, $link->linkedSku, $link->position,
                ], JSON_THROW_ON_ERROR);
            }
        }
        sort($rows, SORT_STRING);

        return hash('sha256', json_encode([$action, $rows], JSON_THROW_ON_ERROR));
    }

    /**
     * SKUs of the products whose links change, in the order they first appear
     *
     * @return list<string>
     */
    public function changedProductSkus(): array
    {
        return self::uniqueProductSkus([...$this->saves, ...$this->deletes]);
    }

    /**
     * SKUs of every product the call changes or skips, in the order they first appear
     *
     * @return list<string>
     */
    public function productSkus(): array
    {
        return self::uniqueProductSkus([...$this->saves, ...$this->deletes, ...$this->skipped]);
    }

    /**
     * The linked SKUs of the links that start at the given product
     *
     * @param list<ProductLink> $links
     * @return list<string>
     */
    public static function linkedSkusFrom(string $productSku, array $links): array
    {
        return array_values(array_map(
            static fn (ProductLink $link): string => $link->linkedSku,
            array_filter($links, static fn (ProductLink $link): bool => $link->isFrom($productSku))
        ));
    }

    /**
     * @param list<ProductLink> $links
     * @return list<string>
     */
    private static function uniqueProductSkus(array $links): array
    {
        return array_values(array_reduce(
            $links,
            static fn (array $skus, ProductLink $link): array => $skus
                + [CatalogProducts::key($link->productSku) => $link->productSku],
            []
        ));
    }
}
