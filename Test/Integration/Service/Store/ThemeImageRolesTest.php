<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Service\Store;

use Magento\Framework\App\Area;
use Magento\Framework\View\Design\Theme\FlyweightFactory;
use Magento\Framework\View\DesignInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MagoAssistant\Mago\Service\Store\ThemeImageRoles;
use PHPUnit\Framework\TestCase;

/**
 * Issue #394 against Magento's own view.xml merge, on the theme the test install runs. Roles of a
 * theme's own, and the fallbacks, are covered by the unit test.
 */
final class ThemeImageRolesTest extends TestCase
{
    public function testTheRolesComeFromTheViewXmlOfTheStoreViewsTheme(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $storeId = (int)$objectManager->get(StoreManagerInterface::class)->getStore('default')->getId();

        // The theme loads, so the roles below are read from it and are not the fallback for a broken one
        $themeKey = $objectManager->get(DesignInterface::class)
            ->getConfigurationDesignTheme(Area::AREA_FRONTEND, ['store' => $storeId]);
        $theme = $objectManager->get(FlyweightFactory::class)->create((string)$themeKey, Area::AREA_FRONTEND);
        self::assertContains($theme->getCode(), ['Magento/luma', 'Magento/blank']);

        // swatch_image is in Magento_Swatches' view.xml, but falls back to the base image
        self::assertSame(
            ['image', 'small_image', 'thumbnail'],
            $objectManager->create(ThemeImageRoles::class)->forStore($storeId)
        );
    }
}
