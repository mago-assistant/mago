<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Form\FieldAssist;

use MagoAssistant\Mago\Model\Form\PageContext;
use MagoAssistant\Mago\Service\Skills\Marketing\CouponManager\RuleConditionBuilder;
use MagoAssistant\Mago\Service\Skills\Marketing\CouponManager\RuleConditionDescriber;
use MagoAssistant\Mago\Service\Skills\Marketing\CouponManager\RuleConditionValidator;
use MagoAssistant\Mago\Service\Skills\Marketing\CouponManager\RuleConditionVocabulary as Vocabulary;

/**
 * The conditions part of a field assist proposal on a price rule form. "Only when the subtotal is
 * above 50" and "only bags" are not form fields but Magento's condition trees:
 *
 * - a cart price rule has two: rule_conditions (checked on the cart) and rule_actions (which cart
 *   items get the discount);
 * - a catalog price rule has one: rule_conditions, which products get the discount, written in the
 *   same product rule grammar as the cart rule's rule_actions.
 *
 * The model writes them in the vocabulary coupon_manager uses, they are checked by the same
 * validator, described in the same words, and rendered by Magento's own blocks (RuleTreeRenderer),
 * so the browser can put them on the form for the administrator to tweak and save. Nothing is
 * saved here.
 */
class RuleTreeProposal
{
    public const CART_RULE_FORM = 'sales_rule_form';
    public const CATALOG_RULE_FORM = 'catalog_rule_form';
    public const PARAM_CONDITIONS = 'rule_conditions';
    public const PARAM_ACTIONS = 'rule_actions';

    /* The form section each tree sits in, which the browser opens before swapping the tree in */
    private const CART_CONDITIONS_SECTION = 'conditions';
    private const CART_ACTIONS_SECTION = 'actions';
    private const CATALOG_CONDITIONS_SECTION = 'block_promo_catalog_edit_tab_conditions';

    public function __construct(
        private readonly RuleConditionValidator $validator,
        private readonly RuleConditionBuilder $builder,
        private readonly RuleConditionDescriber $describer,
        private readonly RuleTreeRenderer $renderer
    ) {
    }

    public function isOffered(?PageContext $pageContext): bool
    {
        return $this->isCartRule($pageContext) || $this->isCatalogRule($pageContext);
    }

    /**
     * Only the trees the form on screen has; none on any other form.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getParameterSchema(?PageContext $pageContext): array
    {
        if ($this->isCatalogRule($pageContext)) {
            return [
                self::PARAM_CONDITIONS => $this->prefixed(
                    'Catalog price rule forms: the Conditions section, which products get the discount, replaced as '
                    . 'a whole. It takes product rules only, as described here for cart items. Look category ids up '
                    . 'with coupon_manager find_rule_targets first.',
                    Vocabulary::actionsSchema()
                ),
            ];
        }

        if (!$this->isCartRule($pageContext)) {
            return [];
        }

        return [
            self::PARAM_CONDITIONS => $this->prefixed(
                'Cart price rule forms: the Conditions section, replaced as a whole. Look category ids up with '
                . 'coupon_manager find_rule_targets first.',
                Vocabulary::conditionsSchema()
            ),
            self::PARAM_ACTIONS => $this->prefixed(
                'Cart price rule forms: the "apply the rule only to cart items matching" tree of the Actions '
                . 'section, replaced as a whole.',
                Vocabulary::actionsSchema()
            ),
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    public function hasTrees(array $params): bool
    {
        return ($params[self::PARAM_CONDITIONS] ?? null) !== null || ($params[self::PARAM_ACTIONS] ?? null) !== null;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function findRefusal(array $params, PageContext $pageContext, int $adminUserId): ?string
    {
        if (!$this->hasTrees($params)) {
            return null;
        }

        if ($this->isCatalogRule($pageContext)) {
            return $this->findCatalogRefusal($params, $adminUserId);
        }

        if (!$this->isCartRule($pageContext)) {
            return 'Conditions can only be proposed on a cart or catalog price rule form.';
        }

        return $this->cartShapeError($params) ?? $this->validator->findTargetError(
            $this->tree($params, self::PARAM_CONDITIONS),
            $this->tree($params, self::PARAM_ACTIONS),
            $adminUserId
        );
    }

    /**
     * What the browser puts on the form, per tree: Magento's own rendering, the section it is in
     * and a sentence for the preview. Only for a proposal findRefusal() accepted.
     *
     * @param array<string, mixed> $params
     * @return list<array<string, string>>
     */
    public function toDirective(array $params, PageContext $pageContext, int $adminUserId): array
    {
        return $this->isCatalogRule($pageContext)
            ? $this->catalogDirective($params, $pageContext, $adminUserId)
            : $this->cartDirective($params, $pageContext, $adminUserId);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function findCatalogRefusal(array $params, int $adminUserId): ?string
    {
        if (($params[self::PARAM_ACTIONS] ?? null) !== null) {
            return 'A catalog price rule has no rule_actions: put which products get the discount in rule_conditions.';
        }

        return $this->validator->findActionsError($params[self::PARAM_CONDITIONS])
            ?? $this->validator->findTargetError(null, $this->tree($params, self::PARAM_CONDITIONS), $adminUserId);
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, string>>
     */
    private function catalogDirective(array $params, PageContext $pageContext, int $adminUserId): array
    {
        $products = (array)$this->tree($params, self::PARAM_CONDITIONS);

        return [[
            'part' => RuleTreeRenderer::PART_CONDITIONS,
            'form' => self::CATALOG_RULE_FORM,
            'section' => self::CATALOG_CONDITIONS_SECTION,
            'description' => $this->describer->describeActions($products, $adminUserId),
        ] + $this->renderer->renderCatalogRule($this->builder->buildActions($products), $pageContext->entityId)];
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, string>>
     */
    private function cartDirective(array $params, PageContext $pageContext, int $adminUserId): array
    {
        $conditions = $this->tree($params, self::PARAM_CONDITIONS);
        $actions = $this->tree($params, self::PARAM_ACTIONS);

        return array_values(array_filter([
            $conditions === null ? null : [
                'part' => RuleTreeRenderer::PART_CONDITIONS,
                'form' => self::CART_RULE_FORM,
                'section' => self::CART_CONDITIONS_SECTION,
                'description' => $this->describer->describeConditions($conditions, $adminUserId),
            ] + $this->renderer->renderCartRule(RuleTreeRenderer::PART_CONDITIONS, $this->builder->buildConditions($conditions), $pageContext->entityId),
            $actions === null ? null : [
                'part' => RuleTreeRenderer::PART_ACTIONS,
                'form' => self::CART_RULE_FORM,
                'section' => self::CART_ACTIONS_SECTION,
                'description' => $this->describer->describeActions($actions, $adminUserId),
            ] + $this->renderer->renderCartRule(RuleTreeRenderer::PART_ACTIONS, $this->builder->buildActions($actions), $pageContext->entityId),
        ]));
    }

    private function isCartRule(?PageContext $pageContext): bool
    {
        return $pageContext !== null && $pageContext->namespace === self::CART_RULE_FORM;
    }

    private function isCatalogRule(?PageContext $pageContext): bool
    {
        return $pageContext !== null && $pageContext->namespace === self::CATALOG_RULE_FORM;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function cartShapeError(array $params): ?string
    {
        $conditions = $params[self::PARAM_CONDITIONS] ?? null;
        $actions = $params[self::PARAM_ACTIONS] ?? null;

        return ($conditions === null ? null : $this->validator->findConditionsError($conditions))
            ?? ($actions === null ? null : $this->validator->findActionsError($actions));
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function prefixed(string $prefix, array $schema): array
    {
        $schema['description'] = $prefix . ' ' . (string)($schema['description'] ?? '');

        return $schema;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private function tree(array $params, string $key): ?array
    {
        return ($params[$key] ?? null) === null ? null : Vocabulary::treeFromInput($params[$key]);
    }
}
