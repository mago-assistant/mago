<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Catalog\LayeredNavigation;

use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Catalog\Model\ResourceModel\Attribute as AttributeResource;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute as AttributeModel;
use MagoAssistant\Mago\Api\Skill\ActionInterface;
use MagoAssistant\Mago\Service\Skills\Catalog\LayeredNavigation;
use MagoAssistant\Mago\Service\Skills\Catalog\LayeredNavigation\FilterAttributes;
use MagoAssistant\Mago\Service\Skills\Catalog\LayeredNavigation\OptionSelection;
use MagoAssistant\Mago\Service\Skills\Catalog\LayeredNavigation\RenameFilterAction;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAuthorization;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The actions as the chat reaches them: through the skill's execute(), which types each one as an
 * ActionInterface before it runs
 */
final class LayeredNavigationSkillTest extends TestCase
{
    /** @var array<string, string> Data set on the attribute model before it is saved */
    private array $saved = [];

    #[Test]
    public function everyActionTheSkillIsGivenIsAnAction(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 6) . '/etc/di.xml');
        $items = $xml->xpath(
            '//type[@name="' . LayeredNavigation::class . '"]/arguments/argument[@name="actions"]/item'
        );

        self::assertNotEmpty($items);
        foreach ($items as $item) {
            self::assertTrue(
                is_subclass_of((string)$item, ActionInterface::class),
                (string)$item['name'] . ' does not implement ActionInterface'
            );
        }
    }

    #[Test]
    public function renameFilterSavesTheLabelThroughTheSkill(): void
    {
        $filterAttributes = $this->createStub(FilterAttributes::class);
        $filterAttributes->method('attribute')->willReturn([
            'attribute_id' => 9,
            'code' => 'resolution',
            'label' => 'Resolution',
            'input' => 'select',
        ]);
        $model = $this->createStub(AttributeModel::class);
        $model->method('setData')->willReturnCallback(function (string $key, string $value) use ($model) {
            $this->saved[$key] = $value;
            return $model;
        });
        $repository = $this->createStub(ProductAttributeRepositoryInterface::class);
        $repository->method('get')->willReturn($model);

        $skill = new LayeredNavigation(new FakeAuthorization(), [
            'rename_filter' => new RenameFilterAction(
                new OptionSelection($filterAttributes),
                $repository,
                $this->createStub(AttributeResource::class)
            ),
        ]);
        $result = $skill->execute(
            ['action' => 'rename_filter', 'attribute' => 'resolution', 'label' => 'Megapixels']
        );

        self::assertTrue($result['success']);
        self::assertSame(['frontend_label' => 'Megapixels'], $this->saved);
    }
}
