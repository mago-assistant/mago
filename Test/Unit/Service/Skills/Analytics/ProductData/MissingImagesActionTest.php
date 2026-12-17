<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Analytics\ProductData;

use Magento\Catalog\Api\Data\ProductTypeInterface;
use Magento\Catalog\Api\ProductTypeListInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use MagoAssistant\Mago\Api\Tool\ToolError;
use MagoAssistant\Mago\Service\Skills\Analytics\ProductData;
use MagoAssistant\Mago\Service\Skills\Analytics\ProductData\AttributeFillRateAction;
use MagoAssistant\Mago\Service\Skills\Analytics\ProductData\MissingImagesAction;
use MagoAssistant\Mago\Service\Skills\Analytics\ProductData\MissingImagesReport;
use MagoAssistant\Mago\Service\Skills\Catalog\CategoryData\ActiveStores;
use MagoAssistant\Mago\Service\Store\ThemeImageRoles;
use MagoAssistant\Mago\Service\Url\EntityRouteMap;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAttributeFillRateReport;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAuthorization;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MissingImagesActionTest extends TestCase
{
    /** @var list<array{int,int,bool,?string,int}> store, website, only live, type and limit per report call */
    private array $calls = [];

    /** @var list<array{list<int>,int}> product ids and store id per details call */
    private array $detailCalls = [];

    /** @var list<int> Store views the details stub shows every product as disabled in */
    private array $disabledIn = [];

    /** @var array<int,list<string>> Image roles of the theme per store view */
    private array $themeRoles = [1 => ThemeImageRoles::DEFAULT_ROLES, 2 => ThemeImageRoles::DEFAULT_ROLES];

    /** @var array<int,list<string>> Store id => the roles the report was asked to check */
    private array $checkedRoles = [];

    /** @var array<int,array<int,list<string>>> Store id => product id => roles the report finds without an image */
    private array $missingRoles = [];

    #[Test]
    public function aProductMissingImagesInSeveralStoreViewsIsListedOnce(): void
    {
        $result = $this->action([
            1 => [7 => MissingImagesReport::REASON_NO_GALLERY],
            2 => [7 => MissingImagesReport::REASON_NO_GALLERY],
        ])->execute(['action' => 'missing_images'], 1);

        self::assertSame(1, $result['product_count']);
        self::assertSame('default, nl', $result['products'][0]['missing_in_stores']);
        self::assertSame('SKU-7', $result['products'][0]['sku']);
        self::assertSame(MissingImagesReport::REASON_NO_GALLERY, $result['products'][0]['reason']);
        self::assertSame('catalog/product/edit/id/7', $result['products'][0]['admin_url']);
        self::assertSame([1, 1], array_column($result['stores'], 'product_count'));
        self::assertFalse($result['is_partial']);
    }

    /**
     * An image hidden in one store view only, next to a base image missing in another
     */
    #[Test]
    public function aProductMissingImagesForAnotherReasonInAnotherStoreViewGetsItsOwnRow(): void
    {
        $result = $this->action([
            1 => [7 => MissingImagesReport::REASON_ALL_DISABLED],
            2 => [7 => MissingImagesReport::REASON_NO_ROLE_IMAGE],
        ])->execute(['action' => 'missing_images'], 1);

        self::assertSame(1, $result['product_count']);
        self::assertSame(
            [
                [MissingImagesReport::REASON_ALL_DISABLED, 'default'],
                [MissingImagesReport::REASON_NO_ROLE_IMAGE, 'nl'],
            ],
            array_map(static fn (array $row): array => [$row['reason'], $row['missing_in_stores']], $result['products'])
        );
    }

    /**
     * #393: enabled in nl, disabled in default. A row listed for nl only shows the product the way nl
     * does, not the way the first checked store view does.
     */
    #[Test]
    public function aRowShowsTheProductTheWayTheFirstStoreViewItIsListedForDoes(): void
    {
        $this->disabledIn = [1];

        $result = $this->action([
            1 => [8 => MissingImagesReport::REASON_NO_GALLERY],
            2 => [
                7 => MissingImagesReport::REASON_NO_GALLERY,
                8 => MissingImagesReport::REASON_NO_GALLERY,
            ],
        ])->execute(['action' => 'missing_images'], 1);

        self::assertSame(
            [['SKU-8', 'default, nl', 'disabled'], ['SKU-7', 'nl', 'enabled']],
            array_map(
                static fn (array $row): array => [$row['sku'], $row['missing_in_stores'], $row['status']],
                $result['products']
            )
        );
        self::assertSame([[[8], 1], [[7], 2]], $this->detailCalls);
    }

    /**
     * #394: a Hyvä store view whose theme shows its main image from a role of its own is checked on it
     */
    #[Test]
    public function eachStoreViewIsCheckedOnTheImageRolesOfItsTheme(): void
    {
        $this->themeRoles[2] = ['main_image', 'small_image', 'thumbnail'];

        $result = $this->action([])->execute(['action' => 'missing_images'], 1);

        self::assertSame([1 => ThemeImageRoles::DEFAULT_ROLES, 2 => $this->themeRoles[2]], $this->checkedRoles);
        self::assertSame(
            ['image, small_image, thumbnail', 'main_image, small_image, thumbnail'],
            array_column($result['stores'], 'image_roles')
        );
    }

    #[Test]
    public function aProductMissingOtherRolesInAnotherStoreViewGetsItsOwnRow(): void
    {
        $this->missingRoles = [1 => [7 => ['thumbnail']], 2 => [7 => ['small_image', 'thumbnail']]];

        $result = $this->action([
            1 => [7 => MissingImagesReport::REASON_NO_ROLE_IMAGE],
            2 => [7 => MissingImagesReport::REASON_NO_ROLE_IMAGE],
        ])->execute(['action' => 'missing_images'], 1);

        self::assertSame(1, $result['product_count']);
        self::assertSame(
            [
                [MissingImagesReport::REASON_NO_ROLE_IMAGE, 'thumbnail', 'default'],
                [MissingImagesReport::REASON_NO_ROLE_IMAGE, 'small_image, thumbnail', 'nl'],
            ],
            array_map(
                static fn (array $row): array => [$row['reason'], $row['missing_roles'], $row['missing_in_stores']],
                $result['products']
            )
        );
    }

    #[Test]
    public function aProductMissingTheSameRolesInSeveralStoreViewsIsListedOnce(): void
    {
        $this->missingRoles = [1 => [7 => ['small_image']], 2 => [7 => ['small_image']]];

        $result = $this->action([
            1 => [7 => MissingImagesReport::REASON_NO_ROLE_IMAGE],
            2 => [7 => MissingImagesReport::REASON_NO_ROLE_IMAGE],
        ])->execute(['action' => 'missing_images'], 1);

        self::assertCount(1, $result['products']);
        self::assertSame('small_image', $result['products'][0]['missing_roles']);
        self::assertSame('default, nl', $result['products'][0]['missing_in_stores']);
    }

    /**
     * @return array<string,array{0:array<string,mixed>,1:bool}>
     */
    public static function onlyLiveInputs(): array
    {
        return [
            'omitted means on' => [[], true],
            'false turns it off' => [['only_live' => false], false],
            'the string "false" too' => [['only_live' => 'false'], false],
            'garbage keeps the default' => [['only_live' => 'maybe'], true],
        ];
    }

    #[Test]
    #[DataProvider('onlyLiveInputs')]
    public function onlyLiveIsOnUnlessTurnedOff(array $params, bool $expected): void
    {
        $result = $this->action([])->execute(['action' => 'missing_images'] + $params, 1);

        self::assertSame($expected, $result['only_live']);
        self::assertSame([$expected, $expected], array_column($this->calls, 2));
    }

    #[Test]
    public function inactiveStoreViewsAreSkippedAndEachUsesItsWebsite(): void
    {
        $this->action([])->execute(['action' => 'missing_images'], 1);

        self::assertSame([[1, 1, true, null, 50], [2, 5, true, null, 50]], $this->calls);
        self::assertSame([], $this->detailCalls);
    }

    #[Test]
    public function oneStoreViewCanBeChecked(): void
    {
        $this->action([2 => [7 => MissingImagesReport::REASON_NO_GALLERY]])
            ->execute(['action' => 'missing_images', 'store' => 'NL'], 1);

        self::assertSame([[2, 5, true, null, 50]], $this->calls);
        self::assertSame([[[7], 2]], $this->detailCalls);
    }

    #[Test]
    public function anUnknownOrInactiveStoreViewIsAnError(): void
    {
        self::assertSame(
            ToolError::MissingStoreView->result(),
            $this->action([])->execute(['action' => 'missing_images', 'store' => 'closed'], 1)
        );
        self::assertSame([], $this->calls);
    }

    /**
     * The simple products behind a configurable often have no images on purpose
     */
    #[Test]
    public function oneProductTypeCanBeCheckedHoweverItIsSpelled(): void
    {
        $result = $this->action([])->execute(['action' => 'missing_images', 'type' => ' Configurable '], 1);

        self::assertSame('configurable', $result['type']);
        self::assertSame(['configurable', 'configurable'], array_column($this->calls, 3));
    }

    #[Test]
    public function everyProductTypeIsCheckedWhenNoneIsGiven(): void
    {
        $result = $this->action([])->execute(['action' => 'missing_images', 'type' => ''], 1);

        self::assertSame('', $result['type']);
        self::assertSame([null, null], array_column($this->calls, 3));
    }

    #[Test]
    public function anUnknownProductTypeIsAnErrorThatNamesTheTypes(): void
    {
        self::assertSame(
            ['error' => 'Unknown product type: gift. Product types: simple, configurable'],
            $this->action([])->execute(['action' => 'missing_images', 'type' => 'gift'], 1)
        );
        self::assertSame([], $this->calls);
    }

    /**
     * Only the listed products are looked up, so a large count does not load every product's details.
     */
    #[Test]
    public function theListIsCutAtTheLimitButTheCountIsNot(): void
    {
        $result = $this->action([1 => [
            7 => MissingImagesReport::REASON_NO_GALLERY,
            8 => MissingImagesReport::REASON_NO_ROLE_IMAGE,
            9 => MissingImagesReport::REASON_NO_ROLE_IMAGE,
        ]])->execute(['action' => 'missing_images', 'limit' => 2], 1);

        self::assertSame(3, $result['product_count']);
        self::assertSame(2, $result['shown']);
        self::assertTrue($result['is_partial']);
        self::assertSame(2, $this->calls[0][4]);
        self::assertSame([[[7, 8], 1]], $this->detailCalls);
    }

    #[Test]
    public function aListCutAcrossStoreViewsIsPartialEvenWhenShownMatchesTheCount(): void
    {
        $result = $this->action([
            1 => [
                7 => MissingImagesReport::REASON_NO_GALLERY,
                8 => MissingImagesReport::REASON_NO_GALLERY,
            ],
            2 => [9 => MissingImagesReport::REASON_NO_GALLERY],
        ])->execute(['action' => 'missing_images', 'limit' => 2], 1);

        self::assertSame(2, $result['product_count']);
        self::assertSame(2, $result['shown']);
        self::assertSame(['SKU-7', 'SKU-8'], array_column($result['products'], 'sku'));
        self::assertTrue($result['is_partial']);
    }

    #[Test]
    public function aProductWhoseReasonsFillTheLimitMakesTheListPartial(): void
    {
        $result = $this->action([
            1 => [7 => MissingImagesReport::REASON_ALL_DISABLED],
            2 => [7 => MissingImagesReport::REASON_NO_GALLERY],
        ])->execute(['action' => 'missing_images', 'limit' => 1], 1);

        self::assertSame(1, $result['product_count']);
        self::assertSame(1, $result['shown']);
        self::assertTrue($result['is_partial']);
    }

    #[Test]
    public function aStoreWithoutProductsMissingImagesAnswersWithZero(): void
    {
        $result = $this->action([])->execute(['action' => 'missing_images'], 1);

        self::assertSame(0, $result['product_count']);
        self::assertSame(0, $result['shown']);
        self::assertSame([], $result['products']);
        self::assertFalse($result['is_partial']);
    }

    #[Test]
    public function listingProductsNeedsTheProductsAclAndChangesNothing(): void
    {
        self::assertSame('Magento_Catalog::products', $this->action([])->getAclResource());
        self::assertTrue($this->action([])->isReadOnly());
    }

    #[Test]
    public function everyParameterIsNamedForThisActionOnTheSharedTool(): void
    {
        $schema = $this->action([])->getParameterSchema();

        self::assertSame(['store', 'only_live', 'type', 'limit'], array_keys($schema));
        foreach (['only_live', 'type'] as $parameter) {
            self::assertStringStartsWith('missing_images: ', $schema[$parameter]['description'], $parameter);
        }
    }

    /**
     * attribute_fill_rate takes store as well and registers first, and the tool keeps the first
     * description of a parameter, so the one the model sees has to cover both actions.
     */
    #[Test]
    public function theStoreDescriptionOnTheProductDataToolCoversBothActions(): void
    {
        $skill = new ProductData(new FakeAuthorization(), $this->createStub(EntityRouteMap::class), [
            'attribute_fill_rate' => new AttributeFillRateAction(
                new FakeAttributeFillRateReport(),
                new ActiveStores($this->createStub(StoreManagerInterface::class))
            ),
            'missing_images' => $this->action([]),
        ]);

        $description = $skill->getParameterSchema()['properties']['store']['description'];

        self::assertStringContainsString('attribute_fill_rate: ', $description);
        self::assertStringContainsString('missing_images: ', $description);
    }

    #[Test]
    public function everyResultFieldIsClassified(): void
    {
        $action = $this->action([1 => [7 => MissingImagesReport::REASON_NO_GALLERY]]);
        $result = $action->execute(['action' => 'missing_images'], 1);
        $keys = array_merge(
            array_keys($result),
            array_keys($result['stores'][0]),
            array_keys($result['products'][0])
        );

        $classified = array_keys($action->getFieldClassification());
        self::assertSame([], array_diff($keys, $classified, ['stores', 'products']));
    }

    /**
     * @param array<int,array<int,string>> $reasonsByStore Store id => product id => reason
     */
    private function action(array $reasonsByStore): MissingImagesAction
    {
        $report = $this->createStub(MissingImagesReport::class);
        $report->method('forStore')->willReturnCallback(
            function (
                int $storeId,
                int $websiteId,
                array $roles,
                bool $onlyLive,
                ?string $type,
                int $limit
            ) use ($reasonsByStore): array {
                $this->calls[] = [$storeId, $websiteId, $onlyLive, $type, $limit];
                $this->checkedRoles[$storeId] = $roles;
                $reasons = $reasonsByStore[$storeId] ?? [];
                return [
                    'count' => count($reasons),
                    'reasons' => array_slice($reasons, 0, $limit, true),
                    'missing_roles' => $this->missingRoles[$storeId] ?? [],
                ];
            }
        );
        $report->method('details')->willReturnCallback(function (array $productIds, int $storeId): array {
            $this->detailCalls[] = [$productIds, $storeId];
            $details = [];
            foreach ($productIds as $id) {
                $details[$id] = [
                    'sku' => 'SKU-' . $id,
                    'name' => 'Product ' . $id,
                    'type' => 'simple',
                    'status' => in_array($storeId, $this->disabledIn, true) ? 'disabled' : 'enabled',
                    'visibility' => 'Catalog, Search',
                ];
            }
            return $details;
        });

        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn([
            $this->store(1, 'default', 1, true),
            $this->store(2, 'nl', 5, true),
            $this->store(3, 'closed', 1, false),
        ]);

        $productTypes = $this->createStub(ProductTypeListInterface::class);
        $productTypes->method('getProductTypes')->willReturn([
            $this->productType('simple'),
            $this->productType('configurable'),
        ]);

        $secureAdminUrl = $this->createStub(SecureAdminUrl::class);
        $secureAdminUrl->method('getUrl')->willReturnCallback(
            static fn (string $route, array $params): string => $route . '/id/' . $params['id']
        );

        $imageRoles = $this->createStub(ThemeImageRoles::class);
        $imageRoles->method('forStore')->willReturnCallback(fn (int $storeId): array => $this->themeRoles[$storeId]);

        return new MissingImagesAction(
            $report,
            new ActiveStores($storeManager),
            $productTypes,
            $secureAdminUrl,
            $imageRoles
        );
    }

    private function store(int $id, string $code, int $websiteId, bool $active): Store
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn($id);
        $store->method('getCode')->willReturn($code);
        $store->method('getName')->willReturn(ucfirst($code));
        $store->method('getWebsiteId')->willReturn($websiteId);
        $store->method('getIsActive')->willReturn($active);

        return $store;
    }

    private function productType(string $code): ProductTypeInterface
    {
        $type = $this->createStub(ProductTypeInterface::class);
        $type->method('getName')->willReturn($code);

        return $type;
    }
}
