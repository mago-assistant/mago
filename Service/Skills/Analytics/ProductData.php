<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Analytics;

use Magento\Framework\AuthorizationInterface;
use MagoAssistant\Mago\Service\Skills\AbstractSkill;
use MagoAssistant\Mago\Service\Url\EntityRouteMap;

class ProductData extends AbstractSkill
{
    /**
     * attribute_fill_rate and missing_images both take a store view code, and the tool keeps the first
     * description of a parameter (AbstractSkill::buildParameterSchema), so both declare this one.
     */
    public const STORE_DESCRIPTION = 'Store view code. attribute_fill_rate: read its values with the default as '
        . 'fallback, for the products in its website; omit for the default scope values of every product. '
        . 'missing_images: check only that store view; omit for every active store view.';

    public function __construct(
        AuthorizationInterface $authorization,
        private readonly EntityRouteMap $entityRouteMap,
        array $actions = []
    ) {
        parent::__construct($authorization, $actions);
    }

    public function getName(): string
    {
        return 'product_data';
    }

    /**
     * Every action here reads the catalog the Products grid shows, so its resource gates it
     * (#148). low_stock declares its own, which ToolAccess asks first.
     */
    public function getMagentoAcl(array $input = []): string
    {
        return $this->entityRouteMap->getListAclResource('product') ?? '';
    }

    protected function getBaseDescription(): string
    {
        return 'Query product catalog data.';
    }
}
