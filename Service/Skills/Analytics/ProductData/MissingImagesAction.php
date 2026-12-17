<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Analytics\ProductData;

use Magento\Catalog\Api\ProductTypeListInterface;
use Magento\Store\Api\Data\StoreInterface;
use MagoAssistant\Mago\Api\Skill\ActionInterface;
use MagoAssistant\Mago\Api\Tool\ToolError;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Skills\Analytics\ProductData;
use MagoAssistant\Mago\Service\Skills\Catalog\CategoryData\ActiveStores;
use MagoAssistant\Mago\Service\Skills\ResultLimit;
use MagoAssistant\Mago\Service\Store\ThemeImageRoles;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;

/**
 * Issue #383: "which products have no image?" for the whole catalog, per store view.
 */
class MissingImagesAction implements ActionInterface
{
    private const DEFAULT_LIMIT = 50;

    public function __construct(
        private readonly MissingImagesReport $report,
        private readonly ActiveStores $activeStores,
        private readonly ProductTypeListInterface $productTypes,
        private readonly SecureAdminUrl $secureAdminUrl,
        private readonly ThemeImageRoles $imageRoles
    ) {
    }

    public function getName(): string
    {
        return 'missing_images';
    }

    public function getDescription(): string
    {
        return 'Products a store view shows without an image: no gallery images at all, every gallery image '
            . 'hidden in that store view, or no image set for an image role the theme of that store view shows, '
            . 'read from its view.xml. By default only live products (enabled, in the '
            . 'website, visible in the catalog), which leaves out the simple products behind a configurable; '
            . 'only_live false checks every product and type narrows it to one product type. Checks every '
            . 'active store view, or the one given by store';
    }

    public function getParameterSchema(): array
    {
        return [
            'store' => [
                'type' => 'string',
                'description' => ProductData::STORE_DESCRIPTION,
            ],
            'only_live' => [
                'type' => 'boolean',
                'description' => 'missing_images: only enabled products that are in the website and visible in '
                    . 'the catalog. Default true; false also checks disabled and not visible products.',
            ],
            'type' => [
                'type' => 'string',
                'description' => 'missing_images: only products of this type, such as simple or configurable. '
                    . 'Omit for every product type.',
            ],
            'limit' => [
                'type' => 'integer',
                'minimum' => 1,
                'maximum' => ResultLimit::MAX,
                'description' => 'Maximum number of rows to list. Default ' . self::DEFAULT_LIMIT . '.',
            ],
        ];
    }

    public function getAclResource(): ?string
    {
        return 'Magento_Catalog::products';
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function getFieldClassification(): array
    {
        return [
            'only_live' => [PiiClass::PUBLIC],
            'type' => [PiiClass::PUBLIC],
            'store_code' => [PiiClass::PUBLIC],
            'store_name' => [PiiClass::PUBLIC],
            'image_roles' => [PiiClass::PUBLIC],
            'product_count' => [PiiClass::PUBLIC],
            'shown' => [PiiClass::PUBLIC],
            'is_partial' => [PiiClass::PUBLIC],
            'sku' => [PiiClass::PUBLIC],
            'name' => [PiiClass::PUBLIC],
            'status' => [PiiClass::PUBLIC],
            'visibility' => [PiiClass::PUBLIC],
            'reason' => [PiiClass::PUBLIC],
            'missing_roles' => [PiiClass::PUBLIC],
            'missing_in_stores' => [PiiClass::PUBLIC],
            'admin_url' => [PiiClass::TOKENISE, 'url'],
        ];
    }

    public function getInstructions(): string
    {
        return 'Lead with product_count and the per-store totals, then a table with SKU linked with admin_url, '
            . 'name, reason and the store views. Write each admin_url token exactly as it came back. reason '
            . '"no_gallery" means the product has no gallery images; "all_disabled" means every gallery image is '
            . 'hidden in that store view; "no_role_image" means it has images to show, but none is set there for '
            . 'the image roles in missing_roles, which the theme of that store view uses in places such as listings '
            . 'or the cart. image_roles on a store total are the roles its theme uses. A product is listed once per '
            . 'reason and missing roles, so it appears twice when its store views differ. '
            . 'product_count is the highest per-store count; the per-store counts are exact. Say whether only_live '
            . 'was on, and name the product type when type was given. When is_partial is true, say the table shows '
            . 'part of the products, and that a row may not name every store view it is missing in, since each store '
            . 'view is cut at the limit on its own. Only the catalog data is checked, not whether the image files '
            . 'are on disk.';
    }

    public function execute(array $params, int $adminUserId): array
    {
        $stores = $this->activeStores->select(trim((string)($params['store'] ?? '')));
        if ($stores === null) {
            return ToolError::MissingStoreView->result();
        }

        $typeInput = trim((string)($params['type'] ?? ''));
        $type = $typeInput === '' ? null : $this->productType($typeInput);
        if ($typeInput !== '' && $type === null) {
            return ['error' => 'Unknown product type: ' . $typeInput . '. Product types: '
                . implode(', ', $this->productTypeCodes())];
        }

        $onlyLive = filter_var($params['only_live'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
        $limit = ResultLimit::fromParams($params, self::DEFAULT_LIMIT);
        $storeTotals = [];
        /** @var array<int,array<string,array{reason:string,missing_roles:list<string>,stores:list<string>}>> $byProduct
         *     product id => reason and missing roles => the store views */
        $byProduct = [];
        foreach ($stores as $store) {
            // #394: the roles its theme reads images from, not a fixed list
            $roles = $this->imageRoles->forStore((int)$store->getId());
            $result = $this->report->forStore(
                (int)$store->getId(),
                (int)$store->getWebsiteId(),
                $roles,
                $onlyLive,
                $type,
                $limit
            );

            $storeTotals[] = [
                'store_code' => (string)$store->getCode(),
                'store_name' => (string)$store->getName(),
                'image_roles' => implode(', ', $roles),
                'product_count' => $result['count'],
            ];
            foreach ($result['reasons'] as $productId => $reason) {
                $missingRoles = $result['missing_roles'][$productId] ?? [];
                $key = $reason . ':' . implode(',', $missingRoles);
                $byProduct[$productId][$key] ??= [
                    'reason' => $reason,
                    'missing_roles' => $missingRoles,
                    'stores' => [],
                ];
                $byProduct[$productId][$key]['stores'][] = (string)$store->getCode();
            }
        }

        $rows = [];
        foreach ($byProduct as $productId => $productRows) {
            foreach ($productRows as $row) {
                $rows[] = ['product_id' => $productId] + $row;
            }
        }
        $isCut = count($rows) > $limit || $this->hasUnlistedProducts($storeTotals, $byProduct);
        $rows = array_slice($rows, 0, $limit);

        $details = $this->details($rows, $stores);
        $shown = [];
        foreach ($rows as $i => $row) {
            $product = $details[$i];
            if ($product === null) {
                continue;
            }
            $shown[] = $product + [
                'reason' => $row['reason'],
                'missing_roles' => implode(', ', $row['missing_roles']),
                'missing_in_stores' => implode(', ', $row['stores']),
                'admin_url' => $this->secureAdminUrl->getUrl('catalog/product/edit', ['id' => $row['product_id']]),
            ];
        }

        return [
            'only_live' => $onlyLive,
            'type' => $type ?? '',
            'stores' => $storeTotals,
            // Each store view is counted, not every product id loaded: the store view with the most.
            'product_count' => max([0, ...array_column($storeTotals, 'product_count')]),
            'shown' => count($shown),
            'is_partial' => $isCut || count($shown) < count($rows),
            'products' => $shown,
        ];
    }

    /**
     * Name, status and visibility of each row's product as the first store view the row is listed
     * for shows them (#393): another checked store view can have it disabled or named differently.
     *
     * @param list<array{product_id:int,reason:string,missing_roles:list<string>,stores:list<string>}> $rows
     * @param list<StoreInterface> $stores The checked store views
     * @return list<array<string,string>|null> Per row, null when the product is gone
     */
    private function details(array $rows, array $stores): array
    {
        $storeIds = [];
        foreach ($stores as $store) {
            $storeIds[(string)$store->getCode()] = (int)$store->getId();
        }

        $productIds = [];
        foreach ($rows as $row) {
            $productIds[$storeIds[$row['stores'][0]]][] = $row['product_id'];
        }
        $details = [];
        foreach ($productIds as $storeId => $ids) {
            $details[$storeId] = $this->report->details(array_values(array_unique($ids)), $storeId);
        }

        return array_map(
            static fn (array $row): ?array => $details[$storeIds[$row['stores'][0]]][$row['product_id']] ?? null,
            $rows
        );
    }

    /**
     * The product type as Magento spells it, null when it is not one of the store's types.
     */
    private function productType(string $input): ?string
    {
        foreach ($this->productTypeCodes() as $code) {
            if (strcasecmp($code, $input) === 0) {
                return $code;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function productTypeCodes(): array
    {
        $codes = [];
        foreach ($this->productTypes->getProductTypes() as $type) {
            $codes[] = (string)$type->getName();
        }

        return $codes;
    }

    /**
     * Whether a store view counted more products than made it into the per-store scan results.
     *
     * @param list<array{store_code:string,store_name:string,image_roles:string,product_count:int}> $storeTotals
     * @param array<int,array<string,array{reason:string,missing_roles:list<string>,stores:list<string>}>> $byProduct
     */
    private function hasUnlistedProducts(array $storeTotals, array $byProduct): bool
    {
        $listedPerStore = array_count_values(array_merge(...array_map(
            static fn (array $rows): array => array_values(array_unique(array_merge(...array_column($rows, 'stores')))),
            array_values($byProduct)
        )));

        return array_filter(
            $storeTotals,
            static fn (array $total): bool => $total['product_count'] > ($listedPerStore[$total['store_code']] ?? 0)
        ) !== [];
    }
}
