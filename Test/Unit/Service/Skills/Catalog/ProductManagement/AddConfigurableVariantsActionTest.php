<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Catalog\ProductManagement;

use MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement\AddConfigurableVariantsAction;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement\CreateProductAction;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeInternalApiClient;
use MagoAssistant\Mago\Test\Unit\Fakes\PrivacyFixture;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The action creates the children one by one and links them afterwards, so a failure can leave
 * products behind that the parent does not show
 */
final class AddConfigurableVariantsActionTest extends TestCase
{
    private const ADMIN_USER_ID = 7;

    private FakeInternalApiClient $api;

    protected function setUp(): void
    {
        $this->api = (new FakeInternalApiClient())
            ->withResponse('GET', 'products/shirt', [
                'id' => 1,
                'sku' => 'shirt',
                'name' => 'Shirt',
                'type_id' => 'configurable',
                'attribute_set_id' => 4,
                'price' => 10,
            ])
            ->withResponse('GET', 'products/attribute-sets/4/attributes', [['attribute_code' => 'color']])
            ->withResponse('GET', 'products/attributes/color', ['attribute_id' => 93, 'options' => [
                ['value' => '1', 'label' => 'Red'],
                ['value' => '2', 'label' => 'Blue'],
            ]])
            ->withResponse('GET', 'products/shirt-red', ['error' => 'not found'])
            ->withResponse('GET', 'products/shirt-blue', ['error' => 'not found'])
            ->withResponse('POST', 'products', ['sku' => 'created', 'id' => 2])
            ->withResponse('POST', 'configurable-products/shirt/options', ['result' => 5])
            ->withResponse('POST', 'configurable-products/shirt/child', ['result' => true]);
    }

    #[Test]
    public function everyVariantIsCreatedAndLinked(): void
    {
        $result = $this->add(['Red', 'Blue']);

        self::assertTrue($result['success']);
        self::assertSame(['shirt-red', 'shirt-blue'], array_column($result['variants'], 'sku'));
    }

    #[Test]
    public function aVariantThatCannotBeMadeReportsTheProductsAlreadyCreated(): void
    {
        $result = $this->add(['Red', 'Green']);

        self::assertStringStartsWith('Unknown option "Green"', $result['error']);
        self::assertSame('partly_completed', $result['error_code']);
        self::assertSame(['shirt-red'], $result['created_so_far']);
        self::assertSame([], $result['linked_so_far']);
    }

    #[Test]
    public function aFailedLinkReportsTheCreatedProducts(): void
    {
        $this->api->withResponse('POST', 'configurable-products/shirt/child', ['error' => 'DIAGNOSTIC_MARKER']);

        $action = $this->action();
        $seen = PrivacyFixture::filter()->filter($action->getFieldClassification(), $this->add(['Red', 'Blue']));

        self::assertSame(['shirt-red', 'shirt-blue'], $seen['created_so_far']);
        self::assertSame([], $seen['linked_so_far']);
        self::assertStringStartsWith('This action stopped partway.', $seen['error']);
        self::assertStringNotContainsString('DIAGNOSTIC_MARKER', (string)json_encode($seen));
    }

    /**
     * A child that was there before is not something this call did
     */
    #[Test]
    public function aFailureBeforeAnythingWasCreatedIsAPlainFailure(): void
    {
        $this->api->withResponse('GET', 'products/shirt-red', ['sku' => 'shirt-red', 'type_id' => 'simple']);

        self::assertSame(['error'], array_keys($this->add(['Red', 'Green'])));
        self::assertSame([], $this->api->callsOf('POST'));
    }

    /**
     * @param list<string> $colors
     * @return array<string, mixed>
     */
    private function add(array $colors): array
    {
        return $this->action()->execute([
            'parent_sku' => 'shirt',
            'super_attributes' => ['color'],
            'variants' => array_map(static fn (string $color): array => ['attributes' => ['color' => $color]], $colors),
        ], self::ADMIN_USER_ID);
    }

    private function action(): AddConfigurableVariantsAction
    {
        $adminUrl = $this->createStub(SecureAdminUrl::class);
        $adminUrl->method('getUrl')->willReturn('https://example.test/admin/product');

        return new AddConfigurableVariantsAction($this->api, new CreateProductAction($this->api, $adminUrl), $adminUrl);
    }
}
