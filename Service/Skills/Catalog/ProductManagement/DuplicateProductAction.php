<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement;

use Magento\UrlRewrite\Model\Exception\UrlAlreadyExistsException;
use MagoAssistant\Mago\Api\Skill\CautionedActionInterface;
use MagoAssistant\Mago\Api\Skill\ValidatingActionInterface;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;

class DuplicateProductAction implements CautionedActionInterface, ValidatingActionInterface
{
    public function __construct(
        private readonly ProductCopyPlanner $planner,
        private readonly ProductDuplicator $duplicator,
        private readonly SecureAdminUrl $secureAdminUrl,
        private readonly ErrorReporter $errorReporter
    ) {
    }

    public function getName(): string
    {
        return 'duplicate_product';
    }

    public function getDescription(): string
    {
        return 'Copy one existing product one or more times, retaining its attributes, categories, websites, '
            . 'images, options and links. Copies are disabled unless explicitly enabled.';
    }

    public function getParameterSchema(): array
    {
        return [
            'source_sku' => ['type' => 'string', 'description' => 'Existing product to duplicate.'],
            'copies' => [
                'type' => 'array',
                'minItems' => 1,
                'maxItems' => ProductCopyPlanner::MAX_COPIES,
                'description' => 'One object per copy. Only include requested changes. Use [{}] for a plain copy. '
                    . 'Magento generates an unused SKU and URL key when omitted.',
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'sku' => ['type' => 'string', 'description' => 'New, unused SKU.'],
                        'name' => ['type' => 'string'],
                        'url_key' => ['type' => 'string', 'description' => 'URL key without a path or suffix.'],
                        'price' => [
                            'type' => 'number',
                            'minimum' => 0,
                            'description' => 'Base price. Omit when the child products determine the price.',
                        ],
                        'status' => ['type' => 'string', 'enum' => ['disabled', 'enabled']],
                        'attributes' => [
                            'type' => 'object',
                            'description' => 'Values by attribute code, e.g. {"color":"Blue","size":"M"}. '
                                . 'Use existing option labels or IDs. Give a list for a multiselect.',
                        ],
                    ],
                ],
            ],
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
            'source_sku' => [PiiClass::PUBLIC],
            'id' => [PiiClass::PUBLIC],
            'sku' => [PiiClass::PUBLIC],
            'name' => [PiiClass::PUBLIC],
            'status' => [PiiClass::PUBLIC],
            'url_key' => [PiiClass::PUBLIC],
            'label' => [PiiClass::PUBLIC],
            'url' => [PiiClass::TOKENISE, 'url'],
        ];
    }

    public function getInstructions(): string
    {
        return 'Use duplicate_product for copies, even when changing the name or price. Do not invent changes or '
            . 'request the product form. Check option labels with get_attribute_options when needed. '
            . 'Report the actual SKUs, status and edit links returned, and leave the source alone.';
    }

    public function findRefusal(array $params): ?array
    {
        try {
            $this->planner->plan($params);
            return null;
        } catch (ProductCopyRefused $refusal) {
            return ['error' => $refusal->getMessage()];
        } catch (\Throwable $e) {
            return ['error' => $this->errorReporter->report('Checking product copies', $e)];
        }
    }

    public function getCautions(array $params, int $adminUserId): array
    {
        if (!is_string($params['source_sku'] ?? null) || !is_array($params['copies'] ?? null)) {
            return [];
        }
        $lines = [];
        foreach ($params['copies'] as $copy) {
            if (!is_array($copy) || !is_string($copy['sku'] ?? '') || !is_string($copy['status'] ?? '')) {
                continue;
            }
            $lines[] = sprintf(
                'Copy %s to %s (%s) on the same websites.',
                $params['source_sku'],
                $copy['sku'] ?? 'a generated SKU',
                $copy['status'] ?? 'disabled'
            );
        }
        return $lines;
    }

    public function execute(array $params, int $adminUserId): array
    {
        if ($adminUserId <= 0) {
            return ['error' => 'Admin user context is required'];
        }

        try {
            $plan = $this->planner->plan($params);
            $created = $this->duplicator->duplicate($plan['source'], $plan['copies']);
        } catch (UrlAlreadyExistsException) {
            return ['error' => 'A URL for one of the copies is already in use in a store view. Choose a different key.'];
        } catch (ProductCopyRefused $refusal) {
            return ['error' => $refusal->getMessage()];
        } catch (\Throwable $e) {
            return ['error' => $this->errorReporter->report('Duplicating products', $e)];
        }

        $links = [];
        foreach ($created as $copy) {
            $links[] = [
                'label' => 'Edit ' . $copy['sku'],
                'url' => $this->secureAdminUrl->getUrl('catalog/product/edit', ['id' => $copy['id']]),
            ];
        }

        return [
            'success' => true,
            'source_sku' => $plan['source']->getSku(),
            'copies' => $created,
            '_links' => $links,
        ];
    }
}
