<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\ProductLinks;

use LogicException;

/**
 * What a write call would do, or why it would not: the refusal, or the changes and the products
 * they touch.
 */
final readonly class LinkPlan
{
    public const MAX_CHANGES = 200;

    private function __construct(
        private ?string $refusal,
        private ?LinkChangeSet $changes,
        public CatalogProducts $products,
        public ?int $changeCount
    ) {
    }

    /**
     * @param int|null $changeCount How many changes the call asked for, when it is refused for asking too many
     */
    public static function refused(string $reason, ?int $changeCount = null): self
    {
        return new self($reason, null, new CatalogProducts([]), $changeCount);
    }

    public static function of(LinkChangeSet $changes, CatalogProducts $products): self
    {
        $count = $changes->changeCount();
        if ($count > self::MAX_CHANGES) {
            return self::refused(
                'This would change ' . $count . ' product links. The limit is ' . self::MAX_CHANGES
                . ' per call. Narrow the request to fewer links.',
                $count
            );
        }

        return new self(null, $changes, $products, $count);
    }

    public function refusal(): ?string
    {
        return $this->refusal;
    }

    public function changes(): LinkChangeSet
    {
        return $this->changes ?? throw new LogicException('A refused plan has no changes: ' . $this->refusal);
    }
}
