<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Service\Skills\Marketing\CouponManager;

use MagoAssistant\Mago\Api\InternalApiClientInterface;
use MagoAssistant\Mago\Service\Skills\Marketing\CouponManager\CartRuleCatalogReader;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The cart rule form's reads answer what the REST routes would, from the same query parameters, without
 * asking for the catalog ACL resources.
 */
final class CartRuleCatalogReaderTest extends TestCase
{
    private CartRuleCatalogReader $reader;
    private InternalApiClientInterface $apiClient;

    protected function setUp(): void
    {
        $this->reader = MagentoObjectManager::get()->get(CartRuleCatalogReader::class);
        $this->apiClient = MagentoObjectManager::get()->get(InternalApiClientInterface::class);
    }

    #[Test]
    public function itListsCategoriesFromTheRestSearchCriteria(): void
    {
        $result = $this->reader->get('categories/list', $this->apiClient->buildSearchCriteria(
            [['field' => 'entity_id', 'value' => '1,2', 'condition_type' => 'in']],
            2
        ));

        self::assertSame([1, 2], array_map('intval', array_column($result['items'], 'id')));
        self::assertSame(['1', '1/2'], array_column($result['items'], 'path'));
        self::assertArrayHasKey('level', $result['items'][0]);
        self::assertArrayHasKey('name', $result['items'][0]);
    }

    #[Test]
    public function itReadsAProductAttributeWithItsPromoFlag(): void
    {
        $result = $this->reader->get('products/attributes/sku', []);

        self::assertSame('sku', $result['attribute_code']);
        self::assertArrayHasKey('is_used_for_promo_rules', $result);
        self::assertArrayHasKey('frontend_input', $result);
    }

    #[Test]
    public function itFindsPromoAttributes(): void
    {
        $result = $this->reader->get('products/attributes', $this->apiClient->buildSearchCriteria(
            [['field' => 'is_used_for_promo_rules', 'value' => '1', 'condition_type' => 'eq']],
            5
        ));

        self::assertArrayHasKey('items', $result);
        foreach ($result['items'] as $attribute) {
            self::assertSame('1', (string)$attribute['is_used_for_promo_rules']);
        }
    }

    #[Test]
    public function anUnknownAttributeComesBackAsAnError(): void
    {
        $result = $this->reader->get('products/attributes/' . rawurlencode('mago_no_such_attribute'), []);

        self::assertArrayHasKey('error', $result);
    }
}
