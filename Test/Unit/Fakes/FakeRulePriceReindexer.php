<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use Magento\CatalogRule\Model\Rule;
use MagoAssistant\Mago\Service\Skills\Marketing\CatalogPriceRules\RulePriceReindexer;

/**
 * Indexers in one mode, the given affected products for every rule, a limit on how many it
 * recalculates right away, and a record of the rules it reindexed
 */
class FakeRulePriceReindexer extends RulePriceReindexer
{
    /** @var int[] */
    private array $reindexedRuleIds = [];

    /**
     * @param int[] $affectedProductIds
     */
    public function __construct(
        private readonly bool $isAppliedOnSave = false,
        private readonly array $affectedProductIds = [],
        private readonly int $maxProductsRightAway = self::DEFAULT_MAX_PRODUCTS_RIGHT_AWAY
    ) {
    }

    public function getMaxProductsRightAway(): int
    {
        return $this->maxProductsRightAway;
    }

    public function countAffectedProducts(Rule $rule): int
    {
        return count($this->affectedProductIds);
    }

    public function canReindexRightAway(Rule $rule): bool
    {
        return count($this->affectedProductIds) <= $this->maxProductsRightAway;
    }

    public function isAppliedOnSave(): bool
    {
        return $this->isAppliedOnSave;
    }

    public function findAffectedProductIds(Rule $rule): array
    {
        return $this->affectedProductIds;
    }

    public function reindex(Rule $rule): ?int
    {
        if (count($this->affectedProductIds) > $this->maxProductsRightAway) {
            return null;
        }
        $this->reindexedRuleIds[] = (int)$rule->getId();

        return count($this->affectedProductIds);
    }

    /**
     * @return int[]
     */
    public function reindexedRuleIds(): array
    {
        return $this->reindexedRuleIds;
    }
}
