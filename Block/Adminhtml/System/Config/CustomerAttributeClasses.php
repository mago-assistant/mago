<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Block\Adminhtml\System\Config;

use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Skills\Analytics\CustomerData\CustomAttribute;
use MagoAssistant\Mago\Service\Skills\Analytics\CustomerData\CustomAttributes;

/**
 * One choice per custom customer attribute: what the AI provider gets to see of it.
 */
class CustomerAttributeClasses extends Field
{
    protected $_template = 'MagoAssistant_Mago::system/config/customer-attribute-classes.phtml';

    public function __construct(
        Context $context,
        private readonly CustomAttributes $customAttributes,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    protected function _getElementHtml(AbstractElement $element): string
    {
        $this->setData('element', $element);

        return $this->_toHtml();
    }

    /**
     * @return array<string, CustomAttribute>
     */
    public function getAttributes(): array
    {
        return $this->customAttributes->getAll();
    }

    /**
     * @return array<string, string> Stored value => label; the empty value follows the default
     */
    public function getChoices(CustomAttribute $attribute): array
    {
        $labels = $this->classLabels();

        return ['' => (string)__('Default (%1)', $labels[CustomAttribute::DEFAULT_CLASS])]
            + array_intersect_key($labels, array_flip($attribute->allowedClasses()));
    }

    /**
     * What fits the attribute's kind and name, for the merchant to decide on; it is never applied by itself
     */
    public function getSuggestion(CustomAttribute $attribute): string
    {
        return (string)__('Suggested: %1', $this->classLabels()[$attribute->suggestedClass]);
    }

    /**
     * @return array<string, string>
     */
    private function classLabels(): array
    {
        return [
            PiiClass::PUBLIC => (string)__('Readable'),
            PiiClass::TOKENISE => (string)__('Masked'),
            PiiClass::STRIP => (string)__('Hidden'),
        ];
    }

    public function getSelected(CustomAttribute $attribute): string
    {
        $stored = $this->getData('element')->getValue();
        $class = is_array($stored) ? ($stored[$attribute->code] ?? '') : '';

        return in_array($class, $attribute->allowedClasses(), true) ? $class : '';
    }
}
