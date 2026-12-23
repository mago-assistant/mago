<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\CategoryData;

use MagoAssistant\Mago\Api\Skill\ActionInterface;
use MagoAssistant\Mago\Api\Tool\ToolError;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Skills\ResultLimit;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;

/**
 * Finds categories whose name contains a word, in the names each store view shows
 */
class SearchCategoriesAction implements ActionInterface
{
    private const DEFAULT_LIMIT = 50;

    public function __construct(
        private readonly CategoryTree $categoryTree,
        private readonly EmptyCategoriesReport $report,
        private readonly ActiveStores $activeStores,
        private readonly SecureAdminUrl $secureAdminUrl
    ) {
    }

    public function getName(): string
    {
        return 'search_categories';
    }

    public function getDescription(): string
    {
        return 'Find categories by part of their name, case-insensitive, with their path, whether they are enabled '
            . 'and how many products they hold';
    }

    public function getParameterSchema(): array
    {
        return [
            'names' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'description' => 'search_categories: words to look for in the category name; a category matching '
                    . 'any of them is listed, e.g. ["hoodies", "bras"]',
            ],
            'store' => [
                'type' => 'string',
                'description' => 'Store view code to check. Omit for every active store view.',
            ],
            'limit' => [
                'type' => 'integer',
                'minimum' => 1,
                'maximum' => ResultLimit::MAX,
                'description' => 'Maximum number of rows to list. Default 50.',
            ],
        ];
    }

    /**
     * The skill's category resource covers it; product counts are totals, as empty_categories shows them
     */
    public function getAclResource(): ?string
    {
        return null;
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function getFieldClassification(): array
    {
        return [
            'names' => [PiiClass::PUBLIC],
            'match_count' => [PiiClass::PUBLIC],
            'shown' => [PiiClass::PUBLIC],
            'category_id' => [PiiClass::PUBLIC],
            'name' => [PiiClass::PUBLIC],
            'path' => [PiiClass::PUBLIC],
            'level' => [PiiClass::PUBLIC],
            'is_active' => [PiiClass::PUBLIC],
            'is_anchor' => [PiiClass::PUBLIC],
            'assigned_products' => [PiiClass::PUBLIC],
            'live_products' => [PiiClass::PUBLIC],
            'store_codes' => [PiiClass::PUBLIC],
            'admin_url' => [PiiClass::TOKENISE, 'url'],
        ];
    }

    public function getInstructions(): string
    {
        return 'Show the categories as entity cards or a table: path (linked with admin_url), enabled or not, '
            . 'live_products. Write each admin_url token exactly as it came back. live_products is what the '
            . 'storefront lists there: enabled products visible in the catalog, for an anchor category including '
            . 'its subcategories\' products. assigned_products counts the products assigned to the category itself, '
            . 'in any status; a parent category with none of its own is not empty when live_products is above 0. '
            . 'is_active and live_products are store view values: a category is listed once per set of store '
            . 'views where they are the same, store_codes names those store views, and the name and path are '
            . 'those of the first of them. So the same category_id can come back more than once; then say per '
            . 'store view what differs. When match_count exceeds shown, say the list is cut. When nothing matches, '
            . 'say so and suggest a shorter part of the name.';
    }

    public function execute(array $params, int $adminUserId): array
    {
        // A list, or one text the model wrote as "hoodies, bras"
        $given = $params['names'] ?? [];
        $words = array_values(array_filter(array_map(
            static fn ($word) => is_scalar($word) ? trim((string)$word) : '',
            is_array($given) ? $given : explode(',', (string)$given)
        ), static fn (string $word) => $word !== ''));
        if ($words === []) {
            return ['error' => 'search_categories needs "names": one or more words to look for.'];
        }
        $stores = $this->activeStores->select(trim((string)($params['store'] ?? '')));
        if ($stores === null) {
            return ToolError::UnknownStoreView->result();
        }

        /** @var array<string, array<string, mixed>> $matches One row per category and per store view values */
        $matches = [];
        foreach ($stores as $store) {
            $storeId = (int)$store->getId();
            $rootId = $this->activeStores->rootCategoryId($store);
            $categories = $this->categoryTree->below($storeId, $rootId);
            $found = array_filter(
                $categories,
                fn (array $category) => $this->matches($category['name'], $words)
            );
            if ($found === []) {
                continue;
            }
            $assigned = $this->report->assignedCountsUnderRoot($rootId);
            $live = $this->categoryTree->storefrontProductCounts(
                $storeId,
                (int)$store->getWebsiteId(),
                array_keys($found)
            );
            foreach ($found as $id => $category) {
                // Store views only share a row when what they show is the same
                $key = $id . '/' . (int)$category['is_active'] . '/' . ($live[$id] ?? 0);
                if (isset($matches[$key])) {
                    $matches[$key]['store_codes'][] = (string)$store->getCode();
                    continue;
                }
                $matches[$key] = [
                    'category_id' => $id,
                    'name' => $category['name'],
                    'path' => CategoryTree::breadcrumb($categories, $category['path'], $id, $rootId),
                    'level' => $category['level'],
                    'is_active' => $category['is_active'],
                    'is_anchor' => $category['is_anchor'],
                    'assigned_products' => $assigned[$id] ?? 0,
                    'live_products' => $live[$id] ?? 0,
                    'store_codes' => [(string)$store->getCode()],
                ];
            }
        }

        $limit = ResultLimit::fromParams($params, self::DEFAULT_LIMIT);
        $shown = array_map(function (array $row): array {
            $row['store_codes'] = implode(', ', $row['store_codes']);
            $row['admin_url'] = $this->secureAdminUrl->getUrl('catalog/category/edit', ['id' => $row['category_id']]);
            return $row;
        }, array_slice(array_values($matches), 0, $limit));

        return [
            'names' => $words,
            'match_count' => count($matches),
            'shown' => count($shown),
            'categories' => $shown,
        ];
    }

    /**
     * Whether the name contains any of the words, ignoring case
     *
     * @param string $name
     * @param string[] $words
     * @return bool
     */
    private function matches(string $name, array $words): bool
    {
        foreach ($words as $word) {
            if (mb_stripos($name, $word) !== false) {
                return true;
            }
        }

        return false;
    }
}
