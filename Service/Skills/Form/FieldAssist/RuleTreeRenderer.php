<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Form\FieldAssist;

use Magento\CatalogRule\Block\Adminhtml\Promo\Catalog\Edit\Tab\Conditions as CatalogConditionsTab;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\BlockInterface;
use Magento\Framework\View\LayoutFactory;
use Magento\Rule\Model\AbstractModel;
use Magento\SalesRule\Block\Adminhtml\Promo\Quote\Edit\Tab\Actions as ActionsTab;
use Magento\SalesRule\Block\Adminhtml\Promo\Quote\Edit\Tab\Conditions as ConditionsTab;
use Magento\SalesRule\Model\RegistryConstants;
use Magento\SalesRule\Model\RuleFactory;
use MagoAssistant\Mago\Service\Skills\Marketing\CatalogPriceRules\CatalogRuleServices;

/**
 * Renders a rule form's condition tree for proposed conditions, through Magento's own blocks, for
 * a rule that is never saved: the Conditions and the "Apply to" tree of a cart price rule, and the
 * Conditions of a catalog price rule. The browser puts the result where the form's own tree is, so
 * the inputs it posts on Save are exactly the ones Magento would have rendered had the
 * administrator clicked the conditions together.
 *
 * The rule carries the id of the rule on screen (or none for a new one), because Magento derives
 * the tree's element ids and its script object from it. Magento_CatalogRule is optional, so its
 * rule comes from CatalogRuleServices when it is needed, never through the constructor; without
 * the module there is no catalog price rule form to render for.
 */
class RuleTreeRenderer
{
    public const PART_CONDITIONS = 'conditions';
    public const PART_ACTIONS = 'actions';

    private const CART_FORM_NAME = 'sales_rule_form';
    private const CATALOG_FORM_NAME = 'catalog_rule_form';
    private const CATALOG_REGISTRY_KEY = 'current_promo_catalog_rule';

    /* The tab blocks preset these layout names and fail when given another one */
    private const CONDITIONS_BLOCK_NAME = 'conditions_apply_to';
    private const ACTIONS_BLOCK_NAME = 'actions_apply_to';
    private const CATALOG_BLOCK_NAME = 'promo_catalog_edit_tab';

    /* The cart rule's product classes and the catalog rule's own, which take the same rules */
    private const CATALOG_CLASSES = [
        'Magento\\SalesRule\\Model\\Rule\\Condition\\Product\\Combine' => 'Magento\\CatalogRule\\Model\\Rule\\Condition\\Combine',
        'Magento\\SalesRule\\Model\\Rule\\Condition\\Product' => 'Magento\\CatalogRule\\Model\\Rule\\Condition\\Product',
    ];

    public function __construct(
        private readonly RuleFactory $ruleFactory,
        private readonly CatalogRuleServices $catalogRuleServices,
        private readonly Registry $registry,
        private readonly LayoutFactory $layoutFactory,
        private readonly RuleTreePostFormat $postFormat
    ) {
    }

    /**
     * @param array<string, mixed> $tree as RuleConditionBuilder builds it
     * @return array{html: string, fieldset_id: string}
     */
    public function renderCartRule(string $part, array $tree, string $ruleId): array
    {
        $rule = $this->withId($this->ruleFactory->create(), $ruleId);
        $rule->loadPost([$part => $this->postFormat->toPost($tree)]);

        return $part === self::PART_ACTIONS
            ? [
                'html' => $this->renderWith($rule, ActionsTab::class, self::ACTIONS_BLOCK_NAME, RegistryConstants::CURRENT_SALES_RULE),
                'fieldset_id' => $rule->getActionsFieldSetId(self::CART_FORM_NAME),
            ]
            : [
                'html' => $this->renderWith($rule, ConditionsTab::class, self::CONDITIONS_BLOCK_NAME, RegistryConstants::CURRENT_SALES_RULE),
                'fieldset_id' => $rule->getConditionsFieldSetId(self::CART_FORM_NAME),
            ];
    }

    /**
     * @param array<string, mixed> $productTree a product tree as RuleConditionBuilder::buildActions() builds it
     * @return array{html: string, fieldset_id: string}
     */
    public function renderCatalogRule(array $productTree, string $ruleId): array
    {
        $rule = $this->withId($this->catalogRuleServices->createRule(), $ruleId);
        $rule->loadPost([self::PART_CONDITIONS => $this->postFormat->toPost($this->toCatalogClasses($productTree))]);

        return [
            'html' => $this->renderWith($rule, CatalogConditionsTab::class, self::CATALOG_BLOCK_NAME, self::CATALOG_REGISTRY_KEY),
            'fieldset_id' => $rule->getConditionsFieldSetId(self::CATALOG_FORM_NAME),
        ];
    }

    /**
     * @template T of AbstractModel
     * @param T $rule
     * @return T
     */
    private function withId(AbstractModel $rule, string $ruleId): AbstractModel
    {
        if ($ruleId !== '') {
            $rule->setId((int)$ruleId);
        }

        return $rule;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private function toCatalogClasses(array $node): array
    {
        $type = (string)($node['condition_type'] ?? '');
        $node['condition_type'] = self::CATALOG_CLASSES[$type] ?? $type;
        if (is_array($node['conditions'] ?? null)) {
            $node['conditions'] = array_map(
                fn (mixed $child): mixed => is_array($child) ? $this->toCatalogClasses($child) : $child,
                $node['conditions']
            );
        }

        return $node;
    }

    /**
     * The tab blocks read their rule from the registry; whatever was there is put back afterwards.
     * Each render gets a layout of its own, where the block's preset name is free.
     *
     * @param class-string<BlockInterface> $blockClass
     */
    private function renderWith(AbstractModel $rule, string $blockClass, string $blockName, string $registryKey): string
    {
        $previous = $this->registry->registry($registryKey);
        $this->registry->unregister($registryKey);
        $this->registry->register($registryKey, $rule);

        try {
            return (string)$this->layoutFactory->create()->createBlock($blockClass, $blockName)->toHtml();
        } finally {
            $this->registry->unregister($registryKey);
            if ($previous !== null) {
                $this->registry->register($registryKey, $previous);
            }
        }
    }
}
