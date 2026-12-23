<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Tool;

use Magento\Framework\App\Config\ScopeConfigInterface;
use MagoAssistant\Mago\Service\Conversation\ConfirmationChanged;
use MagoAssistant\Mago\Service\Skills\Marketing\CouponManager\CreateCouponAction;

/**
 * Count only permitted writes, using the same inputs and plans that will run. Never trust a
 * total from the provider, the stored preview or the browser.
 */
final class ConfirmationLimits
{
    private const OPERATIONS = [
        'coupon_codes' => ['label' => 'coupon codes', 'singular' => 'coupon code', 'default' => 100],
        'product_links' => ['label' => 'product link changes', 'singular' => 'product link change', 'default' => 200],
    ];

    public function __construct(private readonly ScopeConfigInterface $config)
    {
    }

    /**
     * @param array<string,mixed> $input
     * @return 'coupon_codes'|'product_links'|null
     */
    public function operation(string $tool, array $input): ?string
    {
        $action = $input['action'] ?? null;
        if ($tool === 'coupon_manager' && $action === 'create_coupon') {
            return 'coupon_codes';
        }
        if ($tool === 'product_links' && in_array($action, ['add_links', 'remove_links', 'set_positions'], true)) {
            return 'product_links';
        }

        return null;
    }

    /**
     * @param 'coupon_codes'|'product_links' $type
     * @param array<string,mixed> $input
     * @return array{type:string,count:int}
     */
    public function measure(string $type, array $input, ?PlannedWrite $plan): array
    {
        $count = match ($type) {
            'coupon_codes' => CreateCouponAction::quantity($input),
            'product_links' => $plan?->changeCount,
        };
        if ($count === null || $count < 0) {
            throw new ConfirmationChanged(
                'The number of ' . self::OPERATIONS[$type]['label'] . ' could not be verified. Nothing was saved.'
            );
        }

        return ['type' => $type, 'count' => $count];
    }

    /**
     * Read each applicable limit once per check. Preserve the call indexes, including
     * gaps left by unchecked actions. A zero limit deliberately disables that operation.
     *
     * @param array<int, array{type:string,count:int}> $counts
     * @return array<int, array{type:string,count:int,total:int,limit:int}>
     */
    public function check(array $counts): array
    {
        $totals = [];
        foreach ($counts as $count) {
            $type = $count['type'];
            $totals[$type] = ($totals[$type] ?? 0) + $count['count'];
        }

        $limits = [];
        $errors = [];
        foreach ($totals as $type => $total) {
            $value = $this->config->getValue('mago/tools/' . $type . '_per_confirmation');
            $value = trim((string)($value ?? self::OPERATIONS[$type]['default']));
            if (!ctype_digit($value)) {
                throw new ConfirmationChanged(
                    'The limit for ' . self::OPERATIONS[$type]['label'] . ' could not be verified. Nothing was saved.'
                );
            }
            $limit = (int)$value;
            $limits[$type] = $limit;
            if ($total > $limit) {
                $errors[] = sprintf(
                    'This request includes %d %s. The limit is %d per confirmation.',
                    $total,
                    self::OPERATIONS[$type][$total === 1 ? 'singular' : 'label'],
                    $limit
                );
            }
        }
        if ($errors !== []) {
            throw new ConfirmationChanged(implode(' ', $errors) . ' Nothing was saved. Narrow the request.');
        }

        $details = [];
        foreach ($counts as $index => $count) {
            $type = $count['type'];
            $details[$index] = $count + ['total' => $totals[$type], 'limit' => $limits[$type]];
        }
        return $details;
    }
}
