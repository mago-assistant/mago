<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Analytics\CustomerData;

use Magento\Customer\Api\CustomerMetadataInterface;
use Magento\Customer\Api\Data\AttributeMetadataInterface;
use Magento\Customer\Setup\CustomerSetup;
use Magento\Framework\Exception\NoSuchEntityException;
use MagoAssistant\Mago\Api\Config\RepositoryInterface as ConfigRepository;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Service\Privacy\PiiClass;

/**
 * The customer attributes the store or its modules added on top of Magento's own.
 *
 * is_user_defined does not tell them apart: CustomerSetup stores 0 for an attribute added in a data patch
 * that does not name it. An attribute with is_system = 1 is left out, because Magento's customer API never
 * returns its value and the assistant would report every customer as having none.
 */
class CustomAttributes
{
    /** Forms a customer fills in, so free text from them is written by the customer */
    private const CUSTOMER_FORMS = ['customer_account_create', 'customer_account_edit', 'checkout_register'];

    /**
     * Keys of the action's own answer. An attribute with such a code would take over that key's privacy
     * rule, so it is not offered.
     */
    public const RESERVED_CODES = [
        'customer_id', 'admin_url', 'attributes', 'labels', 'attribute', 'label', 'customers', 'total_count',
        'is_partial', 'searched_by', 'note', 'error', 'message',
    ];

    /** Words in a code or label that point at personal data, in English and Dutch, anywhere in it */
    private const PERSONAL_PARTS = 'phone|telefo|mobile|mobiel|birth|geboort|e-?mail|street|straat|addres|adres'
        . '|name|naam|postcode|postal|zipcode|gender|geslacht|prefix|suffix|passw|wachtwoord|passport|paspoort'
        . '|voorletter|initials|woonplaats';

    /** The same for words too short to look for inside another one; only the start has to match */
    private const PERSONAL_WORDS = 'tel|fax|vat|btw|tax|kvk|coc|iban|bic|bank|bsn|ssn|dob|zip|city|secret|token';

    /** Validation that leaves only a number, as Magento's forms name it */
    private const NUMBER_VALIDATION = '/validate-(?:digits|number|zero-or-greater|greater-than-zero'
        . '|not-negative-number|currency-dollar)/';

    /** @var array<string, CustomAttribute>|null */
    private ?array $attributes = null;

    public function __construct(
        private readonly CustomerMetadataInterface $customerMetadata,
        private readonly CustomerSetup $customerSetup,
        private readonly ConfigRepository $configRepository,
        private readonly ErrorLogger $errorLogger
    ) {
    }

    /**
     * @return array<string, CustomAttribute> By attribute code
     */
    public function getAll(): array
    {
        if ($this->attributes !== null) {
            return $this->attributes;
        }

        try {
            $this->attributes = $this->load();
        } catch (\Throwable $e) {
            // One broken source model must not take the whole chat down; without metadata nothing is readable
            $this->errorLogger->addLog('CustomAttributes', $e->getMessage());
            $this->attributes = [];
        }

        return $this->attributes;
    }

    /**
     * The attributes whose value reaches the AI provider, as itself or as a token
     *
     * @return array<string, CustomAttribute>
     */
    public function getReadable(): array
    {
        return array_filter(
            $this->getAll(),
            static fn (CustomAttribute $attribute): bool => $attribute->privacyClass() !== PiiClass::STRIP
        );
    }

    /**
     * @return array<string, CustomAttribute>
     */
    private function load(): array
    {
        $core = $this->customerSetup->getDefaultEntities()['customer']['attributes'] ?? [];
        $skip = $core + array_flip(self::RESERVED_CODES);
        $customerEditable = $this->customerEditableCodes();
        $choices = $this->configRepository->getCustomerAttributeClasses();

        $attributes = [];
        foreach ($this->customerMetadata->getCustomAttributesMetadata() as $metadata) {
            $code = (string)$metadata->getAttributeCode();
            if (isset($skip[$code])) {
                continue;
            }

            $label = trim((string)$metadata->getFrontendLabel()) ?: $code;
            $kind = $this->kindOf($metadata);
            $isCustomerEditable = isset($customerEditable[$code]);
            $attributes[$code] = new CustomAttribute(
                $code,
                $label,
                $kind,
                $this->optionLabels($metadata->getOptions() ?? []),
                $isCustomerEditable,
                $this->defaultClass($code, $label, $kind, $isCustomerEditable),
                $choices[$code] ?? ''
            );
        }

        return $attributes;
    }

    private function defaultClass(string $code, string $label, AttributeKind $kind, bool $isCustomerEditable): string
    {
        if ($this->looksPersonal($code) || $this->looksPersonal($label)) {
            return PiiClass::STRIP;
        }
        if ($kind !== AttributeKind::Text) {
            return PiiClass::PUBLIC;
        }

        return $isCustomerEditable ? PiiClass::STRIP : PiiClass::TOKENISE;
    }

    private function looksPersonal(string $text): bool
    {
        // "taxNumber" and "tax_number" both start a word at "number"
        $words = (string)preg_replace(['/(?<=[a-z])(?=[A-Z])/', '/_/'], ' ', $text);

        return preg_match('/' . self::PERSONAL_PARTS . '|\b(?:' . self::PERSONAL_WORDS . ')/iu', $words) === 1;
    }

    private function kindOf(AttributeMetadataInterface $metadata): AttributeKind
    {
        return match ($metadata->getFrontendInput()) {
            'boolean' => AttributeKind::Boolean,
            'select' => AttributeKind::Option,
            'multiselect' => AttributeKind::Options,
            default => $this->isValidatedNumber($metadata) ? AttributeKind::Number : AttributeKind::Text,
        };
    }

    private function isValidatedNumber(AttributeMetadataInterface $metadata): bool
    {
        if (!in_array($metadata->getBackendType(), ['int', 'decimal'], true)) {
            return false;
        }
        if (preg_match(self::NUMBER_VALIDATION, (string)$metadata->getFrontendClass()) === 1) {
            return true;
        }
        foreach ($metadata->getValidationRules() ?? [] as $rule) {
            if ($rule->getName() === 'input_validation' && $rule->getValue() === 'numeric') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \Magento\Customer\Api\Data\OptionInterface[] $options
     * @return array<string, string>
     */
    private function optionLabels(array $options): array
    {
        $labels = [];
        foreach ($options as $option) {
            $group = $option->getOptions();
            if ($group) {
                $labels += $this->optionLabels($group);
                continue;
            }
            if ((string)$option->getValue() !== '') {
                $labels[(string)$option->getValue()] = (string)$option->getLabel();
            }
        }

        return $labels;
    }

    /**
     * @return array<string, mixed> Keyed by attribute code
     */
    private function customerEditableCodes(): array
    {
        $codes = [];
        foreach (self::CUSTOMER_FORMS as $form) {
            try {
                $codes += $this->customerMetadata->getAttributes($form);
            } catch (NoSuchEntityException) {
                // Magento's way of saying the form has no attributes
                continue;
            }
        }

        return $codes;
    }
}
