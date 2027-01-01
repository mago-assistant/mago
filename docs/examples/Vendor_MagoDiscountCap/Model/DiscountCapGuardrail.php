<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace Vendor\MagoDiscountCap\Model;

use Magento\SalesRule\Api\RuleRepositoryInterface;
use Magento\User\Model\ResourceModel\User as UserResource;
use Magento\User\Model\UserFactory;
use MagoAssistant\Mago\Api\Guardrail\ActionContext;
use MagoAssistant\Mago\Api\Guardrail\GuardrailDecision;
use MagoAssistant\Mago\Api\Guardrail\GuardrailInterface;

/**
 * Caps the percentage discount of a cart price rule that the Marketing role creates or updates through
 * Mago at 30%. Other roles keep their current permissions.
 */
class DiscountCapGuardrail implements GuardrailInterface
{
    private const ROLE = 'Marketing';
    private const MAX_PERCENT = 30.0;

    public function __construct(
        private readonly UserFactory $userFactory,
        private readonly UserResource $userResource,
        private readonly RuleRepositoryInterface $ruleRepository
    ) {
    }

    public function evaluate(ActionContext $context): GuardrailDecision
    {
        if ($context->toolName !== 'coupon_manager'
            || !in_array($context->action, ['create_rule', 'update_rule'], true)
            || !$this->hasRole($context->adminUserId)
        ) {
            return GuardrailDecision::allow();
        }

        [$isPercent, $amount] = $this->resultingDiscount($context);
        if (!$isPercent || $amount <= self::MAX_PERCENT) {
            return GuardrailDecision::allow();
        }

        return GuardrailDecision::deny(sprintf(
            'Your role may create cart price rules with at most %d%% off. Ask for %d%% or less, or ask a '
                . 'colleague with a larger limit.',
            self::MAX_PERCENT,
            self::MAX_PERCENT
        ));
    }

    /**
     * The discount the rule has after the write. An update only holds what changes, so the rest comes from
     * the saved rule: an update of the amount alone keeps the rule's percentage type.
     *
     * @return array{bool, float}
     */
    private function resultingDiscount(ActionContext $context): array
    {
        $arguments = $context->arguments;
        if ($context->action === 'create_rule') {
            // create_rule saves a rule without a type as a percentage, and refuses a type it does not know
            return [
                ($arguments['discount_type'] ?? 'percent') === 'percent',
                (float)($arguments['discount_amount'] ?? 0),
            ];
        }

        // Throws for an unknown rule, which blocks the write: Mago then explains it could not be checked
        $rule = $this->ruleRepository->getById((int)($arguments['rule_id'] ?? 0));

        return [
            $rule->getSimpleAction() === 'by_percent',
            (float)($arguments['discount_amount'] ?? $rule->getDiscountAmount()),
        ];
    }

    private function hasRole(int $adminUserId): bool
    {
        $user = $this->userFactory->create();
        $this->userResource->load($user, $adminUserId);

        return $user->getRole()->getRoleName() === self::ROLE;
    }
}
