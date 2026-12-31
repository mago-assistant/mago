<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Analytics\ProductData;

use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Eav\Model\Entity\Attribute\Source\AbstractSource;
use MagoAssistant\Mago\Service\Skills\Analytics\ProductData\GetBySkuAction;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeBackendUrl;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeInternalApiClient;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * "Open MH02-S-Red" got a link to the Products grid instead of the product: get_by_sku dropped the
 * product id the API returned, so neither an edit link nor admin_navigator's direct link was possible.
 */
final class GetBySkuActionTest extends TestCase
{
    private const ADMIN_USER_ID = 7;

    #[Test]
    public function itLinksTheProductToItsAdminEditPage(): void
    {
        $action = $this->action(['id' => 1234, 'sku' => 'MH02-S-Red', 'name' => 'Teton Pullover Hoodie-S-Red']);

        $result = $action->execute(['query' => 'MH02-S-Red'], self::ADMIN_USER_ID);

        self::assertArrayHasKey('admin_url', $result);
        self::assertSame('https://shop.test/admin/catalog/product/edit/id/1234/', $result['admin_url']);
    }

    /**
     * A tool result over the size cap keeps only its beginning. A long description must not push the
     * id and the edit link out of what reaches the model (PR #371 review).
     */
    #[Test]
    public function theLinksComeBeforeTheProductFields(): void
    {
        $action = $this->action([
            'id' => 1234,
            'sku' => 'MH02-S-Red',
            'custom_attributes' => [['attribute_code' => 'description', 'value' => str_repeat('<p>Long</p>', 2000)]],
        ]);

        $result = $action->execute(['query' => 'MH02-S-Red'], self::ADMIN_USER_ID);

        self::assertSame(['id', 'admin_url', 'sku'], array_slice(array_keys($result), 0, 3));
    }

    /**
     * With the id the model can also ask admin_navigator for a direct link (entity_type + entity_id).
     */
    #[Test]
    public function itReturnsTheProductIdForAdminNavigator(): void
    {
        $action = $this->action(['id' => '1234', 'sku' => 'MH02-S-Red']);

        $result = $action->execute(['query' => 'MH02-S-Red'], self::ADMIN_USER_ID);

        self::assertSame(1234, $result['id']);
    }

    #[Test]
    public function aProductWithoutAnIdGetsNoLink(): void
    {
        $action = $this->action(['sku' => 'MH02-S-Red', 'name' => 'Teton Pullover Hoodie-S-Red']);

        $result = $action->execute(['query' => 'MH02-S-Red'], self::ADMIN_USER_ID);

        self::assertArrayNotHasKey('admin_url', $result);
        self::assertArrayNotHasKey('id', $result);
        self::assertSame('Teton Pullover Hoodie-S-Red', $result['name']);
    }

    #[Test]
    public function anUnknownSkuIsStillAnErrorWithoutALink(): void
    {
        $action = $this->action(['error' => 'The product that was requested doesn\'t exist.']);

        $result = $action->execute(['query' => 'NOPE'], self::ADMIN_USER_ID);

        self::assertSame(['error' => 'Product not found: NOPE'], $result);
    }

    /**
     * The id and the URL go to the model as tokens, the way admin_navigator's entity_id and every other
     * admin_url do.
     */
    #[Test]
    public function everyReturnedFieldIsClassifiedAndTheLinksAreTokenised(): void
    {
        $action = $this->action([
            'id' => 1234,
            'sku' => 'MH02-S-Red',
            'custom_attributes' => [['attribute_code' => 'special_price', 'value' => '19.99']],
        ]);

        $result = $action->execute(['query' => 'MH02-S-Red'], self::ADMIN_USER_ID);

        $classification = $action->getFieldClassification();
        self::assertSame([], array_diff(array_keys($result), array_keys($classification)));
        self::assertSame(['tokenise', 'entity'], $classification['id']);
        self::assertSame(['tokenise', 'url'], $classification['admin_url']);
    }

    #[Test]
    public function itGivesTheWeightAndTheMerchantsOwnAttributesByLabelForADatasheetCheck(): void
    {
        $result = $this->action([
            'id' => 7,
            'sku' => '24-WB04',
            'weight' => 0.9,
            'custom_attributes' => [
                ['attribute_code' => 'description', 'value' => '<p>A bag</p>'],
                ['attribute_code' => 'material', 'value' => '35,36'],
                ['attribute_code' => 'strap', 'value' => '<b>Adjustable</b> crossbody'],
                ['attribute_code' => 'eco_collection', 'value' => ''],
                ['attribute_code' => 'cost', 'value' => '12.50'],
                ['attribute_code' => 'supplier_contact', 'value' => 'Jane, 0612345678'],
                ['attribute_code' => 'disposal_fee', 'value' => [['country' => 'NL', 'value' => '1.50']]],
            ],
        ])->execute(['query' => '24-WB04'], 1);

        self::assertSame([
            ['attribute' => 'Weight', 'value' => '0.9 kgs'],
            ['attribute' => 'Material', 'value' => 'Nylon, Polyester'],
            ['attribute' => 'Strap', 'value' => 'Adjustable crossbody'],
        ], $result['attributes']);
        self::assertSame('<p>A bag</p>', $result['description'], 'Magento\'s own fields keep their place');
    }

    /**
     * @param array<string,mixed> $product
     */
    private function action(array $product): GetBySkuAction
    {
        $apiClient = (new FakeInternalApiClient())->withResponseForEvery(FakeInternalApiClient::GET, $product);

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturn('kgs');

        return new GetBySkuAction(
            $apiClient,
            new SecureAdminUrl(new FakeBackendUrl()),
            $this->eavConfig(),
            $scopeConfig
        );
    }

    /**
     * description is Magento's own attribute, material a multiselect and strap a text attribute the merchant made.
     * cost and supplier_contact are the merchant's too, but not shown on the storefront; disposal_fee is a fixed
     * product tax, whose value is a list of rows.
     */
    private function eavConfig(): EavConfig
    {
        $source = $this->createMock(AbstractSource::class);
        $source->method('getOptionText')->willReturnCallback(
            static fn (string $id): string => ['35' => 'Nylon', '36' => 'Polyester'][$id] ?? ''
        );
        $config = $this->createMock(EavConfig::class);
        $config->method('getAttribute')->willReturnCallback(function (string $entity, string $code) use ($source) {
            $attribute = $this->createMock(AbstractAttribute::class);
            $attribute->method('getIsUserDefined')->willReturn($code !== 'description');
            $attribute->method('usesSource')->willReturn($code === 'material');
            $attribute->method('getSource')->willReturn($source);
            $attribute->method('getDefaultFrontendLabel')->willReturn(ucfirst(str_replace('_', ' ', $code)));
            $attribute->method('getData')->willReturnCallback(
                static fn (string $key): ?bool => $key === 'is_visible_on_front'
                    ? !in_array($code, ['cost', 'supplier_contact'], true)
                    : null
            );

            return $attribute;
        });

        return $config;
    }
}
