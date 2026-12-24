<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Block\Adminhtml\System\Config;

use Magento\Config\Block\System\Config\Form\Field\FieldArray\AbstractFieldArray;
use Magento\Framework\DataObject;

class OrderChannels extends AbstractFieldArray
{
    private ?OrderChannelSource $sourceRenderer = null;

    protected function _prepareToRender(): void
    {
        $this->addColumn('name', ['label' => __('Channel'), 'class' => 'input-text required-entry']);
        $this->addColumn('source', ['label' => __('Recognised by'), 'renderer' => $this->sourceRenderer()]);
        $this->addColumn('field', ['label' => __('Order field')]);
        $this->addColumn('value', ['label' => __('Value'), 'class' => 'input-text required-entry']);
        $this->_addAfter = false;
        $this->_addButtonLabel = (string)__('Add Channel');
    }

    protected function _prepareArrayRow(DataObject $row): void
    {
        $optionHash = $this->sourceRenderer()->calcOptionHash((string)$row->getData('source'));
        $row->setData('option_extra_attrs', ['option_' . $optionHash => 'selected="selected"']);
    }

    private function sourceRenderer(): OrderChannelSource
    {
        if ($this->sourceRenderer === null) {
            /** @var OrderChannelSource $renderer */
            $renderer = $this->getLayout()->createBlock(
                OrderChannelSource::class,
                '',
                ['data' => ['is_render_to_js_template' => true]]
            );
            $this->sourceRenderer = $renderer;
        }

        return $this->sourceRenderer;
    }
}
