<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Store;

use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Framework\Config\View;
use Magento\Framework\View\ConfigInterface as ViewConfig;
use Magento\Framework\View\Design\Theme\FlyweightFactory;
use Magento\Framework\View\Design\ThemeInterface;
use Magento\Framework\View\DesignInterface;
use MagoAssistant\Mago\Service\Store\ThemeImageRoles;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ThemeImageRolesTest extends TestCase
{
    /**
     * What a Hyvä child theme might declare: Luma's images, with the product page reading a role of its own
     */
    private const HYVA_IMAGES = [
        'category_page_grid' => ['type' => 'small_image', 'width' => 240],
        'product_page_image_large' => ['type' => 'main_image'],
        'product_page_image_medium' => ['type' => 'main_image', 'width' => 700],
        'product_page_image_small' => ['type' => 'thumbnail'],
        'mini_cart_product_thumbnail' => ['type' => 'thumbnail'],
        'swatch_image' => ['type' => 'swatch_image'],
        'swatch_thumb' => ['type' => 'swatch_thumb'],
        'no_type' => ['width' => 100],
    ];

    /** @var array<int,string> Theme id or path per store view, as the design configuration gives it */
    private array $storeThemes = [1 => '4', 2 => '5', 3 => '4'];

    /** @var array<string,array<string,array<string,mixed>>> Product images per theme */
    private array $themeImages = [
        '4' => ['product_base_image' => ['type' => 'image'], 'category_page_grid' => ['type' => 'small_image']],
        '5' => self::HYVA_IMAGES,
    ];

    /** @var list<string> Themes the view configuration was read for */
    private array $reads = [];

    #[Test]
    public function theRolesAreTheImageTypesInTheThemesViewXml(): void
    {
        self::assertSame(['image', 'small_image'], $this->roles()->forStore(1));
        self::assertSame(['main_image', 'small_image', 'thumbnail'], $this->roles()->forStore(2));
    }

    /**
     * swatch_thumb is no product attribute, and a product without a swatch image shows its base image
     * as the swatch, so neither is a role the product can miss
     */
    #[Test]
    public function typesThatAreNoRoleToFillAreLeftOut(): void
    {
        self::assertNotContains('swatch_thumb', $this->roles()->forStore(2));
        self::assertNotContains('swatch_image', $this->roles()->forStore(2));
    }

    #[Test]
    public function storeViewsSharingAThemeReadItsViewXmlOnce(): void
    {
        $roles = $this->roles();
        $roles->forStore(1);
        $roles->forStore(2);
        $roles->forStore(3);

        self::assertSame(['4', '5'], $this->reads);
    }

    #[Test]
    public function aThemeThatCannotBeLoadedGetsMagentosOwnRoles(): void
    {
        $this->storeThemes[1] = 'Vendor/removed';

        self::assertSame(ThemeImageRoles::DEFAULT_ROLES, $this->roles()->forStore(1));
    }

    #[Test]
    public function aThemeWithoutProductImagesGetsMagentosOwnRoles(): void
    {
        $this->themeImages['4'] = [];

        self::assertSame(ThemeImageRoles::DEFAULT_ROLES, $this->roles()->forStore(1));
    }

    private function roles(): ThemeImageRoles
    {
        $design = $this->createStub(DesignInterface::class);
        $design->method('getConfigurationDesignTheme')->willReturnCallback(
            fn (string $area, array $params): string => $this->storeThemes[$params['store']]
        );

        $themeFactory = $this->createStub(FlyweightFactory::class);
        $themeFactory->method('create')->willReturnCallback(function (string $key): ThemeInterface {
            if (!isset($this->themeImages[$key])) {
                throw new \LogicException('Unable to load theme by specified key: ' . $key);
            }
            $theme = $this->createStub(ThemeInterface::class);
            $theme->method('getFullPath')->willReturn($key);
            return $theme;
        });

        $viewConfig = $this->createStub(ViewConfig::class);
        $viewConfig->method('getViewConfig')->willReturnCallback(function (array $params): View {
            $key = $params['themeModel']->getFullPath();
            $this->reads[] = $key;
            $view = $this->createStub(View::class);
            $view->method('getMediaEntities')->willReturnCallback(
                fn (string $module, string $type): array => $module === 'Magento_Catalog' && $type === 'images'
                    ? $this->themeImages[$key]
                    : []
            );
            return $view;
        });

        $imageAttributes = ['image', 'small_image', 'thumbnail', 'swatch_image', 'main_image'];
        $eavConfig = $this->createStub(EavConfig::class);
        $eavConfig->method('getAttribute')->willReturnCallback(
            function (string $entity, string $code) use ($imageAttributes): AbstractAttribute {
                $attribute = $this->createStub(AbstractAttribute::class);
                $attribute->method('getAttributeId')->willReturn(in_array($code, $imageAttributes, true) ? 90 : null);
                $attribute->method('getFrontendInput')->willReturn('media_image');
                return $attribute;
            }
        );

        return new ThemeImageRoles($design, $themeFactory, $viewConfig, $eavConfig);
    }
}
