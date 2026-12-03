<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Marketing\CatalogPriceRules;

use Magento\Catalog\Model\Indexer\Product\Price\Processor as PriceIndexProcessor;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\CatalogRule\Model\Rule;
use Magento\CatalogRule\Model\Rule\Condition\Combine as CatalogRuleCombine;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Magento\Framework\Indexer\CacheContext;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Recalculates the prices one catalog rule gives, right away, whatever mode the indexers run in.
 *
 * Magento's "Apply Rules" only marks the rule indexer invalid, so prices wait for cron. With the
 * indexers on "Update on Save" a rule save already reindexes that rule; on "Update by Schedule" it
 * does not, and Magento's own single-rule reindex then skips the product and price indexers too.
 * This runs those two for just the products the rule reaches now or reached before, and cleans the
 * page cache of those products, as the save does in "Update on Save" mode.
 *
 * That work grows with the number of products, so above maxProductsRightAway it is left to cron
 * through a full reindex instead of timing out the admin request. The limit is checked against the
 * products Magento's SQL pre-filter leaves for validation, before any product is validated one by
 * one, since that validation is itself one query per product for category conditions.
 */
class RulePriceReindexer
{
    public const DEFAULT_MAX_PRODUCTS_RIGHT_AWAY = 5000;

    private const RULE_PRODUCT_TABLE = 'catalogrule_product';

    public function __construct(
        private readonly CatalogRuleServices $catalogRules,
        private readonly ResourceConnection $resourceConnection,
        private readonly PriceIndexProcessor $priceIndexProcessor,
        private readonly CacheContext $cacheContext,
        private readonly EventManagerInterface $eventManager,
        private readonly CacheInterface $cache,
        private readonly ProductCollectionFactory $productCollectionFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly int $maxProductsRightAway = self::DEFAULT_MAX_PRODUCTS_RIGHT_AWAY
    ) {
    }

    /**
     * Whether saving a rule already recalculates its prices: the rule indexer reindexes the saved
     * rule only on "Update on Save", and passes it on to the product rule and price indexers, which
     * each skip it again when they run on a schedule
     */
    public function isAppliedOnSave(): bool
    {
        return !$this->catalogRules->getRuleProductProcessor()->isIndexerScheduled()
            && !$this->catalogRules->getProductRuleProcessor()->isIndexerScheduled()
            && !$this->priceIndexProcessor->isIndexerScheduled();
    }

    public function getMaxProductsRightAway(): int
    {
        return $this->maxProductsRightAway;
    }

    /**
     * How many products a reindex of the rule would touch: exact when it can be recalculated right
     * away, otherwise the upper bound counted in SQL, without validating any product
     */
    public function countAffectedProducts(Rule $rule): int
    {
        $upperBound = $this->countUpperBound($rule);

        return $upperBound > $this->maxProductsRightAway ? $upperBound : count($this->findAffectedProductIds($rule));
    }

    public function canReindexRightAway(Rule $rule): bool
    {
        return $this->countUpperBound($rule) <= $this->maxProductsRightAway;
    }

    /**
     * What the model should offer once a rule was saved, for the save's result message
     */
    public function describeAfterSave(int $ruleId): string
    {
        return $this->isAppliedOnSave()
            ? 'Prices are already recalculated; there is no need to run apply_rules.'
            : 'Prices only change once the catalog rule indexer runs on cron; offer apply_rules with rule_id '
                . $ruleId . ' to recalculate them right away.';
    }

    /**
     * @return int[] The products the rule gives a price now, plus those it gave one at the last reindex
     */
    public function findAffectedProductIds(Rule $rule): array
    {
        $current = (bool)$rule->getIsActive() ? $this->matchingProductIds($rule) : [];

        return array_values(array_unique([...$this->indexedProductIds((int)$rule->getId()), ...$current]));
    }

    /**
     * @return int|null The number of products whose price was recalculated, or null when the rule
     *                  reaches more than maxProductsRightAway and nothing was done
     */
    public function reindex(Rule $rule): ?int
    {
        if (!$this->canReindexRightAway($rule)) {
            return null;
        }

        $productIds = $this->findAffectedProductIds($rule);
        if ($productIds === []) {
            return 0;
        }

        $this->catalogRules->getProductRuleProcessor()->reindexList($productIds, true);
        $this->priceIndexProcessor->reindexList($productIds, true);
        $this->cleanPageCache();

        return count($productIds);
    }

    /**
     * The products still indexed for the rule plus those Magento's SQL pre-filter leaves for
     * validation: never fewer than findAffectedProductIds() returns
     */
    private function countUpperBound(Rule $rule): int
    {
        $indexed = count($this->indexedProductIds((int)$rule->getId()));

        return (bool)$rule->getIsActive() ? $indexed + $this->countProductsToValidate($rule) : $indexed;
    }

    /**
     * The collection Rule::getMatchingProductIds() walks, counted instead of walked
     */
    private function countProductsToValidate(Rule $rule): int
    {
        $collection = $this->productCollectionFactory->create();
        $collection->setStoreId((int)$this->storeManager->getDefaultStoreView()?->getId());
        $collection->addWebsiteFilter(array_map('intval', (array)$rule->getWebsiteIds()));
        $conditions = $rule->getConditions();
        if (!$conditions instanceof CatalogRuleCombine || $conditions->getConditions() === []) {
            return $collection->getSize();
        }

        return $this->catalogRules->getConditionsToCollectionApplier()
            ->applyConditionsToCollection($conditions, $collection)
            ->getSize();
    }

    /**
     * @return int[]
     */
    private function matchingProductIds(Rule $rule): array
    {
        return array_map('intval', array_keys(array_filter(
            $rule->getMatchingProductIds(),
            static fn (array $byWebsite): bool => in_array(true, $byWebsite, true)
        )));
    }

    /**
     * @return int[]
     */
    private function indexedProductIds(int $ruleId): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->distinct()
            ->from($this->resourceConnection->getTableName(self::RULE_PRODUCT_TABLE), ['product_id'])
            ->where('rule_id = ?', $ruleId);

        return array_map('intval', $connection->fetchCol($select));
    }

    /**
     * The price indexer registers the products it touched; this request has to clean them, as
     * Magento's own indexer cache cleaners do
     */
    private function cleanPageCache(): void
    {
        $this->eventManager->dispatch('clean_cache_by_tags', ['object' => $this->cacheContext]);
        $identities = $this->cacheContext->getIdentities();
        if ($identities !== []) {
            $this->cache->clean($identities);
        }
        $this->cacheContext->flush();
    }
}
