<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Store;

use Magento\Catalog\Helper\Image as ImageHelper;
use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\Area;
use Magento\Framework\View\ConfigInterface as ViewConfig;
use Magento\Framework\View\Design\Theme\FlyweightFactory;
use Magento\Framework\View\DesignInterface;

/**
 * Issue #394: the product image roles the storefront theme of a store view shows. Every image in the
 * Magento_Catalog part of a theme's view.xml names the role it is read from in its type, so a theme
 * that shows its main image from a role of its own, as Hyvä themes often do, is checked on that role.
 */
class ThemeImageRoles
{
    /**
     * Magento's own roles, for a theme that cannot be loaded or names no product image role
     */
    public const DEFAULT_ROLES = ['image', 'small_image', 'thumbnail'];

    /**
     * Without a swatch image of its own, a swatch shows the product's base image
     */
    private const FALLS_BACK_TO_BASE_IMAGE = ['swatch_image'];

    /** @var array<string,list<string>> Roles per theme id or path */
    private array $roles = [];

    public function __construct(
        private readonly DesignInterface $design,
        private readonly FlyweightFactory $themeFactory,
        private readonly ViewConfig $viewConfig,
        private readonly EavConfig $eavConfig
    ) {
    }

    /**
     * @return list<string> Attribute codes of the roles, sorted
     */
    public function forStore(int $storeId): array
    {
        $themeKey = (string)$this->design->getConfigurationDesignTheme(Area::AREA_FRONTEND, ['store' => $storeId]);

        return $this->roles[$themeKey] ??= $this->read($themeKey);
    }

    /**
     * @return list<string>
     */
    private function read(string $themeKey): array
    {
        try {
            $theme = $this->themeFactory->create($themeKey, Area::AREA_FRONTEND);
        } catch (\LogicException) {
            return self::DEFAULT_ROLES;
        }

        $images = $this->viewConfig->getViewConfig(['area' => Area::AREA_FRONTEND, 'themeModel' => $theme])
            ->getMediaEntities('Magento_Catalog', ImageHelper::MEDIA_TYPE_CONFIG_NODE);
        $roles = [];
        foreach ($images as $image) {
            $role = (string)($image['type'] ?? '');
            if (!in_array($role, self::FALLS_BACK_TO_BASE_IMAGE, true) && $this->isImageRole($role)) {
                $roles[$role] = $role;
            }
        }
        sort($roles);

        return $roles === [] ? self::DEFAULT_ROLES : $roles;
    }

    /**
     * view.xml also names types that are no product attribute, such as swatch_thumb
     */
    private function isImageRole(string $code): bool
    {
        if ($code === '') {
            return false;
        }
        $attribute = $this->eavConfig->getAttribute(Product::ENTITY, $code);

        return (int)$attribute->getAttributeId() !== 0 && $attribute->getFrontendInput() === 'media_image';
    }
}
