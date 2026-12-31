<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\ProductLinks;

use MagoAssistant\Mago\Service\Privacy\PiiClass;

class AddLinksAction extends LinkWriteAction
{
    public function getName(): string
    {
        return 'add_links';
    }

    public function getDescription(): string
    {
        return 'Link every SKU in linked_skus to every product in skus as link_type, optionally both ways. '
            . 'Existing links are kept as they are; new ones go after the last';
    }

    public function getParameterSchema(): array
    {
        return [
            'skus' => LinkParameters::skus(),
            'linked_skus' => LinkParameters::linkedSkus(),
            'link_type' => LinkParameters::linkType(),
            'two_way' => LinkParameters::twoWay(),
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
            'added_count' => [PiiClass::PUBLIC],
            'already_linked_count' => [PiiClass::PUBLIC],
            'sku' => [PiiClass::PUBLIC],
            'added' => [PiiClass::PUBLIC],
            'already_linked' => [PiiClass::PUBLIC],
        ];
    }

    public function getInstructions(): string
    {
        return 'Say how many links were added to how many products, and name the ones that were already linked.';
    }

    protected function plan(LinkRequest $request, LinkPlanner $planner): LinkPlan
    {
        return $planner->planAdditions($request);
    }

    protected function lines(LinkPlan $plan): array
    {
        return $this->changeLines->forAdditions($plan);
    }

    protected function success(LinkChangeSet $changes): array
    {
        return [
            'success' => true,
            'message' => 'Added ' . count($changes->saves) . ' ' . $changes->type->label() . ' links to '
                . count($changes->changedProductSkus()) . ' products.',
            'link_type' => $changes->type->value,
            'added_count' => count($changes->saves),
            'already_linked_count' => count($changes->skipped),
            'products' => array_map(
                static fn (string $sku): array => [
                    'sku' => $sku,
                    'added' => LinkChangeSet::linkedSkusFrom($sku, $changes->saves),
                    'already_linked' => LinkChangeSet::linkedSkusFrom($sku, $changes->skipped),
                ],
                $changes->productSkus()
            ),
        ];
    }
}
