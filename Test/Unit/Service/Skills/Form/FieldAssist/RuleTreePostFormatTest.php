<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Form\FieldAssist;

use MagoAssistant\Mago\Service\Skills\Form\FieldAssist\RuleTreePostFormat;
use MagoAssistant\Mago\Service\Skills\Marketing\CouponManager\RuleConditionBuilder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RuleTreePostFormatTest extends TestCase
{
    private const COMBINE = 'Magento\SalesRule\Model\Rule\Condition\Combine';
    private const ADDRESS = 'Magento\SalesRule\Model\Rule\Condition\Address';
    private const PRODUCT_COMBINE = 'Magento\SalesRule\Model\Rule\Condition\Product\Combine';
    private const PRODUCT = 'Magento\SalesRule\Model\Rule\Condition\Product';

    #[Test]
    public function itFlattensConditionsTheWayTheRuleFormPostsThem(): void
    {
        $tree = (new RuleConditionBuilder())->buildConditions([
            'match' => 'all',
            'rules' => [['field' => 'subtotal', 'operator' => '>', 'value' => 50]],
        ]);

        self::assertSame([
            '1' => ['type' => self::COMBINE, 'aggregator' => 'all', 'value' => '1'],
            '1--1' => ['type' => self::ADDRESS, 'attribute' => 'base_subtotal', 'operator' => '>', 'value' => '50'],
        ], (new RuleTreePostFormat())->toPost($tree));
    }

    #[Test]
    public function itNumbersNestedChildrenByTheirParent(): void
    {
        $tree = (new RuleConditionBuilder())->buildActions([
            'match' => 'any',
            'rules' => [
                ['attribute' => 'sku', 'operator' => 'is', 'value' => 'MH01'],
                ['group' => ['match' => 'all', 'rules' => [['attribute' => 'category_ids', 'operator' => 'in', 'value' => [4, 5]]]]],
            ],
        ]);

        self::assertSame([
            '1' => ['type' => self::PRODUCT_COMBINE, 'aggregator' => 'any', 'value' => '1'],
            '1--1' => ['type' => self::PRODUCT, 'attribute' => 'sku', 'operator' => '==', 'value' => 'MH01'],
            '1--2' => ['type' => self::PRODUCT_COMBINE, 'aggregator' => 'all', 'value' => '1'],
            '1--2--1' => ['type' => self::PRODUCT, 'attribute' => 'category_ids', 'operator' => '()', 'value' => '4,5'],
        ], (new RuleTreePostFormat())->toPost($tree));
    }
}
