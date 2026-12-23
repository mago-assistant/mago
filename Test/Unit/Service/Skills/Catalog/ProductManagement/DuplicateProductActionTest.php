<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Catalog\ProductManagement;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement\DuplicateProductAction;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement\ProductCopyAttributes;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement\ProductCopyPlanner;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement\ProductDuplicator;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAuthorization;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DuplicateProductActionTest extends TestCase
{
    #[Test]
    public function itPreviewsAndCopiesOnlyTheRequestedChangesAndReportsTheGeneratedSku(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getSku')->willReturn('SHIRT');
        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->expects(self::exactly(2))->method('get')->with('SHIRT', true, 0, true)->willReturn($product);
        $writer = $this->createMock(ProductDuplicator::class);
        $writer->expects(self::once())->method('duplicate')->with($product, [
            ['status' => Status::STATUS_DISABLED],
            ['sku' => 'NEW', 'name' => 'Gift', 'price' => 0.0, 'status' => Status::STATUS_ENABLED],
        ])->willReturn([
            ['id' => 5, 'sku' => 'SHIRT-1', 'status' => 'disabled', 'url_key' => 'shirt-1', 'name' => 'Shirt'],
            ['id' => 6, 'sku' => 'NEW', 'status' => 'enabled', 'url_key' => 'shirt-2', 'name' => 'Gift'],
        ]);
        $action = $this->action($products, $writer);
        $skill = new ProductManagement(new FakeAuthorization(), [$action->getName() => $action]);
        $input = [
            'action' => 'duplicate_product', '_admin_user_id' => 7, 'source_sku' => 'SHIRT',
            'copies' => [[], ['sku' => 'NEW', 'name' => 'Gift', 'price' => 0, 'status' => 'enabled']],
        ];

        self::assertFalse($skill->isReadOnlyAction($input));
        self::assertSame('Magento_Catalog::products', $skill->getActionAcl($input));
        self::assertNull($skill->findRefusal($input));
        $cautions = $skill->getCautions($input, 7);
        self::assertStringContainsString('disabled', $cautions[0]);
        self::assertStringContainsString('NEW (enabled)', $cautions[1]);
        $result = $skill->execute($input);
        self::assertTrue($result['success']);
        self::assertSame(['SHIRT-1', 'NEW'], array_column($result['copies'], 'sku'));
        self::assertSame(['catalog/product/edit/5', 'catalog/product/edit/6'], array_column($result['_links'], 'url'));
        self::assertSame([PiiClass::TOKENISE, 'url'], $action->getFieldClassification()['url']);
    }

    public static function invalidRequests(): iterable
    {
        yield 'missing source' => [['source_sku' => '', 'copies' => [[]]], 'source_sku'];
        yield 'empty list' => [['copies' => []], 'between 1 and'];
        yield 'too many' => [['copies' => array_fill(0, ProductCopyPlanner::MAX_COPIES + 1, [])], 'between 1 and'];
        yield 'bad shape' => [['copies' => ['sku' => 'BLUE']], 'between 1 and'];
        yield 'duplicate sku' => [['copies' => [['sku' => ' A '], ['sku' => 'a']]], 'different SKU'];
        yield 'duplicate url' => [['copies' => [['url_key' => 'a'], ['url_key' => 'a']]], 'different URL key'];
        yield 'empty name' => [['copies' => [[], ['name' => ' ']]], 'name'];
        yield 'bad price' => [['copies' => [[], ['price' => -1]]], 'Price'];
        yield 'bad status' => [['copies' => [[], ['status' => true]]], 'Status'];
        yield 'unsafe field' => [['copies' => [[], ['entity_id' => 7]]], 'only contain'];
        yield 'bad attributes' => [['copies' => [[], ['attributes' => 'color']]], 'attribute code'];
    }

    #[Test]
    #[DataProvider('invalidRequests')]
    public function malformedBatchesNeverReachTheCatalog(array $input, string $reason): void
    {
        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->expects(self::never())->method('get');
        $writer = $this->createMock(ProductDuplicator::class);
        $writer->expects(self::never())->method('duplicate');
        $action = $this->action($products, $writer);
        $input += ['source_sku' => 'SHIRT'];
        $refusal = $action->findRefusal($input);
        self::assertStringContainsString($reason, $refusal['error']);
        self::assertSame($refusal, $action->execute($input, 7));
    }

    #[Test]
    public function aSkuTakenAfterTheConfirmationCardStopsTheWholeBatch(): void
    {
        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('get')->willReturn($this->createStub(Product::class));
        $resource = $this->createMock(ProductResource::class);
        $resource->expects(self::exactly(2))->method('getProductsIdsBySkus')->with(['A', 'B'])
            ->willReturn([], ['B' => 42]);
        $writer = $this->createMock(ProductDuplicator::class);
        $writer->expects(self::never())->method('duplicate');
        $action = $this->action($products, $writer, $resource);
        $params = ['source_sku' => 'SHIRT', 'copies' => [['sku' => 'A'], ['sku' => 'B']]];

        self::assertNull($action->findRefusal($params));
        self::assertSame('SKU "B" already exists.', $action->execute($params, 7)['error']);
    }

    #[Test]
    public function aParentPriceThatMagentoWouldIgnoreIsRefused(): void
    {
        $parent = $this->createStub(Product::class);
        $parent->method('getTypeId')->willReturn('configurable');
        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('get')->willReturn($parent);
        $writer = $this->createMock(ProductDuplicator::class);
        $writer->expects(self::never())->method('duplicate');
        $action = $this->action($products, $writer);
        $result = $action->execute(['source_sku' => 'SHIRT', 'copies' => [[], ['price' => 10]]], 7);
        self::assertStringContainsString('price from its children', $result['error']);
    }

    #[Test]
    public function aMissingAdminOrSourceCannotCreateACopy(): void
    {
        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->expects(self::once())->method('get')->willThrowException(new NoSuchEntityException());
        $writer = $this->createMock(ProductDuplicator::class);
        $writer->expects(self::never())->method('duplicate');
        $action = $this->action($products, $writer);
        $params = ['source_sku' => 'SHIRT', 'copies' => [[]]];

        self::assertStringContainsString('Admin user', $action->execute($params, 0)['error']);
        self::assertStringContainsString('not found', $action->execute($params, 7)['error']);
    }

    private function action(
        ProductRepositoryInterface $products,
        ProductDuplicator $writer,
        ?ProductResource $resource = null
    ): DuplicateProductAction {
        if (!$resource) {
            $resource = $this->createStub(ProductResource::class);
            $resource->method('getProductsIdsBySkus')->willReturn([]);
        }
        $urls = $this->createStub(SecureAdminUrl::class);
        $urls->method('getUrl')->willReturnCallback(static fn ($path, $params) => $path . '/' . $params['id']);
        return new DuplicateProductAction(
            new ProductCopyPlanner(
                $products,
                $resource,
                $this->createStub(CollectionFactory::class),
                new ProductCopyAttributes()
            ),
            $writer,
            $urls,
            $this->createStub(ErrorReporter::class)
        );
    }
}
