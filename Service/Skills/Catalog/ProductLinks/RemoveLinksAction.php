<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\ProductLinks;

use MagoAssistant\Mago\Service\Privacy\PiiClass;

/**
 * Removed links can be added again, only their positions are lost, so this asks with the caution
 * card that lists every link it removes rather than the irreversible one.
 */
class RemoveLinksAction extends LinkWriteAction
{
    public function getName(): string
    {
        return 'remove_links';
    }

    public function getDescription(): string
    {
        return 'Remove the link_type links from the products in skus: the ones to linked_skus, or all of '
            . 'that type when linked_skus is omitted. two_way also removes the links pointing back';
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
            'removed_count' => [PiiClass::PUBLIC],
            'not_linked_count' => [PiiClass::PUBLIC],
            'sku' => [PiiClass::PUBLIC],
            'removed' => [PiiClass::PUBLIC],
            'not_linked' => [PiiClass::PUBLIC],
        ];
    }

    public function getInstructions(): string
    {
        return 'Say how many links were removed from how many products, and name the ones that were not linked.';
    }

    protected function plan(LinkRequest $request, LinkPlanner $planner): LinkPlan
    {
        return $planner->planRemovals($request);
    }

    protected function lines(LinkPlan $plan): array
    {
        return $this->changeLines->forRemovals($plan);
    }

    protected function success(LinkChangeSet $changes): array
    {
        return [
            'success' => true,
            'message' => 'Removed ' . count($changes->deletes) . ' ' . $changes->type->label() . ' links from '
                . count($changes->changedProductSkus()) . ' products.',
            'link_type' => $changes->type->value,
            'removed_count' => count($changes->deletes),
            'not_linked_count' => count($changes->skipped),
            'products' => array_map(
                static fn (string $sku): array => [
                    'sku' => $sku,
                    'removed' => LinkChangeSet::linkedSkusFrom($sku, $changes->deletes),
                    'not_linked' => LinkChangeSet::linkedSkusFrom($sku, $changes->skipped),
                ],
                $changes->productSkus()
            ),
        ];
    }
}
