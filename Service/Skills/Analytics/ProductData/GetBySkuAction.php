<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Analytics\ProductData;

use Magento\Catalog\Model\Product;
use Magento\Directory\Helper\Data as DirectoryHelper;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use MagoAssistant\Mago\Api\Skill\ActionInterface;
use MagoAssistant\Mago\Api\InternalApiClientInterface;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;

class GetBySkuAction implements ActionInterface
{
    private const MAX_VALUE_LENGTH = 300;

    public function __construct(
        private readonly InternalApiClientInterface $apiClient,
        private readonly SecureAdminUrl $secureAdminUrl,
        private readonly EavConfig $eavConfig,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    public function getName(): string
    {
        return 'get_by_sku';
    }

    public function getDescription(): string
    {
        return 'Get single product details by SKU';
    }

    public function getParameterSchema(): array
    {
        return [
            'query' => [
                'type' => 'string',
                'description' => 'Search query or SKU depending on action',
            ],
        ];
    }

    public function getAclResource(): ?string
    {
        return null;
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function getFieldClassification(): array
    {
        return [
            'sku' => [PiiClass::PUBLIC],
            'name' => [PiiClass::PUBLIC],
            'price' => [PiiClass::PUBLIC],
            'special_price' => [PiiClass::PUBLIC],
            'status' => [PiiClass::PUBLIC],
            'type' => [PiiClass::PUBLIC],
            'description' => [PiiClass::PUBLIC],
            'short_description' => [PiiClass::PUBLIC],
            'meta_title' => [PiiClass::PUBLIC],
            'meta_description' => [PiiClass::PUBLIC],
            'url_key' => [PiiClass::PUBLIC],
            'attributes' => [PiiClass::PUBLIC],
            'attribute' => [PiiClass::PUBLIC],
            'value' => [PiiClass::PUBLIC],
            'id' => [PiiClass::TOKENISE, 'entity'],
            'admin_url' => [PiiClass::TOKENISE, 'url'],
        ];
    }

    public function getInstructions(): string
    {
        return 'To check a product against a datasheet the administrator attached, compare its attributes, weight '
            . 'and description with the document and answer with a short table (attribute, value in the store, value '
            . 'in the datasheet), followed by the values only one of them has.';
    }

    public function execute(array $params, int $adminUserId): array
    {
        $sku = $params['query'] ?? '';
        if (!$sku) {
            return ['error' => 'SKU is required'];
        }

        if (!$adminUserId) {
            return ['error' => 'Admin user context is required'];
        }

        $result = $this->apiClient->get('products/' . urlencode($sku), [], $adminUserId);

        if (isset($result['error'])) {
            return ['error' => 'Product not found: ' . $sku];
        }

        $customAttributes = [];
        foreach ($result['custom_attributes'] ?? [] as $attr) {
            $customAttributes[$attr['attribute_code']] = $attr['value'];
        }

        return $this->links($result) + $this->product($result, $customAttributes);
    }

    /**
     * @param array<string,mixed> $result
     * @param array<string,mixed> $customAttributes
     * @return array<string,mixed>
     */
    private function product(array $result, array $customAttributes): array
    {
        return [
            'sku' => $result['sku'] ?? '',
            'name' => $result['name'] ?? '',
            'price' => (float)($result['price'] ?? 0),
            'special_price' => isset($customAttributes['special_price'])
                ? (float)$customAttributes['special_price']
                : null,
            'status' => ($result['status'] ?? 2) == 1 ? 'enabled' : 'disabled',
            'type' => $result['type_id'] ?? '',
            'description' => $customAttributes['description'] ?? '',
            'short_description' => $customAttributes['short_description'] ?? '',
            'meta_title' => $customAttributes['meta_title'] ?? '',
            'meta_description' => $customAttributes['meta_description'] ?? '',
            'url_key' => $customAttributes['url_key'] ?? '',
            'attributes' => $this->attributes($result, $customAttributes),
        ];
    }

    /**
     * The weight with its unit and the merchant's own attributes the storefront shows, labelled as the admin
     * shows them, so a product can be checked against its datasheet. Only storefront attributes: internal
     * ones (a purchase price, a supplier contact) never go to the AI provider. An option is given by its
     * label; an empty value, or a structured one such as a fixed product tax, is left out.
     *
     * @param array<string,mixed> $result
     * @param array<string,mixed> $customAttributes
     * @return list<array{attribute: string, value: string}>
     */
    private function attributes(array $result, array $customAttributes): array
    {
        $rows = isset($result['weight'])
            ? [['attribute' => 'Weight', 'value' => $this->weight($result['weight'])]]
            : [];
        foreach ($customAttributes as $code => $value) {
            $attribute = $this->eavConfig->getAttribute(Product::ENTITY, (string)$code);
            if (!$attribute->getIsUserDefined() || !$attribute->getData('is_visible_on_front')
                || $value === null || $value === '' || $value === []
                || (is_array($value) && (!$attribute->usesSource() || array_filter($value, 'is_scalar') !== $value))
            ) {
                continue;
            }
            $raw = $attribute->usesSource() ? $this->optionLabels($attribute, $value) : (string)$value;
            $text = trim(strip_tags($raw));
            if ($text === '') {
                continue;
            }
            $rows[] = [
                'attribute' => (string)($attribute->getDefaultFrontendLabel() ?: $code),
                'value' => mb_substr($text, 0, self::MAX_VALUE_LENGTH),
            ];
        }

        return $rows;
    }

    private function weight(mixed $weight): string
    {
        $unit = (string)$this->scopeConfig->getValue(DirectoryHelper::XML_PATH_WEIGHT_UNIT);

        return trim((string)$weight . ' ' . $unit);
    }

    /**
     * The labels of the selected options; a multiselect holds its option ids comma separated
     */
    private function optionLabels(AbstractAttribute $attribute, mixed $value): string
    {
        $labels = [];
        foreach (explode(',', is_array($value) ? implode(',', $value) : (string)$value) as $optionId) {
            $label = $attribute->getSource()->getOptionText($optionId);
            $labels[] = is_array($label) ? implode(', ', $label) : (string)$label;
        }

        return implode(', ', array_filter($labels, static fn (string $label): bool => $label !== ''));
    }

    /**
     * The product id and its edit page, so the model can link the product directly or hand the id to
     * admin_navigator. Nothing when the API returned no id. They go first in the result: a result over
     * the size cap keeps only its beginning, and a long description must not push them out.
     *
     * @param array<string,mixed> $result
     * @return array{id?:int,admin_url?:string}
     */
    private function links(array $result): array
    {
        $id = (int)($result['id'] ?? 0);
        if ($id === 0) {
            return [];
        }

        return [
            'id' => $id,
            'admin_url' => $this->secureAdminUrl->getUrl('catalog/product/edit', ['id' => $id]),
        ];
    }
}
