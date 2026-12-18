<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use Magento\Catalog\Api\Data\ProductAttributeInterface;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Framework\Exception\NoSuchEntityException;

class AttributeCatalog implements AttributeCatalogInterface
{
    /** @var array<string, ?AttributeInfo> */
    private array $found = [];

    public function __construct(
        private readonly ProductAttributeRepositoryInterface $attributeRepository
    ) {
    }

    public function find(string $attributeCode): ?AttributeInfo
    {
        if (!array_key_exists($attributeCode, $this->found)) {
            $this->found[$attributeCode] = $this->load($attributeCode);
        }

        return $this->found[$attributeCode];
    }

    private function load(string $attributeCode): ?AttributeInfo
    {
        try {
            $attribute = $this->attributeRepository->get($attributeCode);
        } catch (NoSuchEntityException) {
            return null;
        }

        return new AttributeInfo(
            (string)$attribute->getAttributeCode(),
            (string)$attribute->getDefaultFrontendLabel(),
            (string)$attribute->getFrontendInput(),
            (string)$attribute->getBackendType(),
            (bool)$attribute->getIsUnique(),
            (bool)$attribute->getIsRequired(),
            $this->scope($attribute),
            array_change_key_case($this->optionLabels($attribute), CASE_LOWER),
            array_flip($this->optionLabels($attribute))
        );
    }

    private function scope(ProductAttributeInterface $attribute): string
    {
        if (!$attribute instanceof Attribute) {
            return AttributeInfo::SCOPE_STORE;
        }

        return match (true) {
            $attribute->isScopeGlobal() => AttributeInfo::SCOPE_GLOBAL,
            $attribute->isScopeWebsite() => AttributeInfo::SCOPE_WEBSITE,
            default => AttributeInfo::SCOPE_STORE,
        };
    }

    /**
     * @return array<string, string> option label => option id
     */
    private function optionLabels(ProductAttributeInterface $attribute): array
    {
        if (!$attribute instanceof Attribute || !$attribute->usesSource()) {
            return [];
        }

        $options = [];
        foreach ($attribute->getSource()->getAllOptions() as $option) {
            if (!is_array($option) || is_array($option['value'] ?? null) || (string)($option['value'] ?? '') === '') {
                continue;
            }
            $options[trim((string)$option['label'])] = (string)$option['value'];
        }

        return $options;
    }
}
