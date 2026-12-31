<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\ProductLinks;

use MagoAssistant\Mago\Service\Privacy\PiiClass;

class SetPositionsAction extends LinkWriteAction
{
    public function getName(): string
    {
        return 'set_positions';
    }

    public function getDescription(): string
    {
        return 'Reorder the link_type links of one product (sku): linked_skus first, in the order given, then '
            . 'the others in their current order';
    }

    public function getParameterSchema(): array
    {
        return [
            'sku' => LinkParameters::sku(),
            'linked_skus' => LinkParameters::linkedSkus(),
            'link_type' => LinkParameters::linkType(),
        ];
    }

    public function getAclResource(): ?string
    {
        return 'Magento_Catalog::products';
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function getFieldClassification(): array
    {
        return [
            'success' => [PiiClass::PUBLIC],
            'message' => [PiiClass::PUBLIC],
            'link_type' => [PiiClass::PUBLIC],
            'sku' => [PiiClass::PUBLIC],
            'position' => [PiiClass::PUBLIC],
        ];
    }

    public function getInstructions(): string
    {
        return '';
    }

    protected function plan(LinkRequest $request, LinkPlanner $planner): LinkPlan
    {
        return $planner->planPositions($request);
    }

    protected function lines(LinkPlan $plan): array
    {
        return $this->changeLines->forPositions($plan);
    }

    protected function success(LinkChangeSet $changes): array
    {
        $productSku = $changes->changedProductSkus()[0] ?? '';

        return [
            'success' => true,
            'message' => 'Moved ' . count($changes->saves) . ' ' . $changes->type->label() . ' links of '
                . $productSku . '.',
            'link_type' => $changes->type->value,
            'sku' => $productSku,
            'moved' => array_map(
                static fn (ProductLink $link): array => ['sku' => $link->linkedSku, 'position' => $link->position],
                $changes->saves
            ),
        ];
    }
}
