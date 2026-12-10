<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Debug\ProductDebug;

use Magento\Catalog\Api\Data\ProductAttributeMediaGalleryEntryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\Store;
use MagoAssistant\Mago\Service\Skills\Debug\ProductDebug\MediaGalleryAction;
use MagoAssistant\Mago\Service\Store\ThemeImageRoles;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Issue #394: the image roles are those the theme of each store view shows, not a fixed three.
 */
final class MediaGalleryActionTest extends TestCase
{
    private const FILE = '/h/e/helmet.jpg';

    /** @var array<int,list<string>> Image roles of the theme per store view */
    private array $themeRoles = [1 => ThemeImageRoles::DEFAULT_ROLES, 2 => ['main_image', 'small_image', 'thumbnail']];

    /** @var array<int,array<string,?string>> Image role values per store id, 0 being the default scope */
    private array $roleValues = [];

    #[Test]
    public function eachStoreViewIsCheckedOnTheImageRolesOfItsTheme(): void
    {
        $this->roleValues = [
            0 => ['image' => self::FILE, 'small_image' => self::FILE, 'thumbnail' => self::FILE, 'main_image' => null],
        ];

        $result = $this->action()->execute(['sku' => 'helmet'], 1);

        [$default, $hyva] = $result['store_views'];
        self::assertSame(ThemeImageRoles::DEFAULT_ROLES, array_keys($default['image_roles']));
        self::assertSame([], $default['issues']);
        self::assertSame(['main_image', 'small_image', 'thumbnail'], array_keys($hyva['image_roles']));
        self::assertSame(['Image role "main_image" is not set'], $hyva['issues']);
    }

    /**
     * The default scope values feed every store view, so they are checked on each role one of them shows
     */
    #[Test]
    public function theDefaultScopeIsCheckedOnTheRolesOfEveryStoreView(): void
    {
        $this->roleValues = [0 => ['image' => self::FILE, 'small_image' => null, 'thumbnail' => self::FILE]];

        $result = $this->action()->execute(['sku' => 'helmet'], 1);

        self::assertSame(
            ['image', 'main_image', 'small_image', 'thumbnail'],
            array_keys($result['global_scope']['image_roles'])
        );
        self::assertSame(
            ['Image role "main_image" is not set', 'Small image is not set'],
            $result['global_scope']['issues']
        );
    }

    #[Test]
    public function aRoleUnsetInOneStoreViewOnlyIsFlaggedAsOverriddenThere(): void
    {
        $this->roleValues = [
            0 => ['image' => self::FILE, 'small_image' => self::FILE, 'thumbnail' => self::FILE,
                'main_image' => self::FILE],
            2 => ['main_image' => 'no_selection'],
        ];

        $result = $this->action()->execute(['sku' => 'helmet'], 1);

        self::assertSame([], $result['store_views'][0]['issues']);
        self::assertSame(
            ['Image role "main_image" is not set (overridden on this store view)'],
            $result['store_views'][1]['issues']
        );
    }

    private function action(): MediaGalleryAction
    {
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('get')->willReturnCallback(
            fn (string $sku, bool $editMode, int $storeId): Product => $this->product($storeId)
        );

        $storeRepository = $this->createStub(StoreRepositoryInterface::class);
        $storeRepository->method('getList')->willReturn([
            $this->store(0, 'admin'),
            $this->store(1, 'default'),
            $this->store(2, 'hyva'),
        ]);

        $imageRoles = $this->createStub(ThemeImageRoles::class);
        $imageRoles->method('forStore')->willReturnCallback(fn (int $storeId): array => $this->themeRoles[$storeId]);

        return new MediaGalleryAction($productRepository, $storeRepository, $imageRoles);
    }

    /**
     * One shown gallery image, and the role values of the store view with the default scope as fallback
     */
    private function product(int $storeId): Product
    {
        $values = ($this->roleValues[$storeId] ?? []) + ($this->roleValues[0] ?? []);

        $entry = $this->createStub(ProductAttributeMediaGalleryEntryInterface::class);
        $entry->method('getId')->willReturn(1);
        $entry->method('getFile')->willReturn(self::FILE);
        $entry->method('isDisabled')->willReturn(false);
        $entry->method('getTypes')->willReturn([]);

        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(7);
        $product->method('getMediaGalleryEntries')->willReturn([$entry]);
        $product->method('getData')->willReturnCallback(fn (string $code): ?string => $values[$code] ?? null);

        return $product;
    }

    private function store(int $id, string $code): Store
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn($id);
        $store->method('getCode')->willReturn($code);
        $store->method('getName')->willReturn(ucfirst($code));

        return $store;
    }
}
