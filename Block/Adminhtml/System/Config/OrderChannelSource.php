<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Block\Adminhtml\System\Config;

use Magento\Framework\View\Element\Html\Select;
use MagoAssistant\Mago\Service\Skills\Sales\OrderManager\Document\OrderChannels;

/**
 * The "Recognised by" dropdown in a row of the order channels
 */
class OrderChannelSource extends Select
{
    public function setInputName(string $name): self
    {
        return $this->setData('name', $name);
    }

    public function setInputId(string $id): self
    {
        return $this->setId($id);
    }

    protected function _toHtml(): string
    {
        if (!$this->getOptions()) {
            $this->setOptions([
                ['value' => OrderChannels::BY_CUSTOMER_GROUP, 'label' => __('Customer group (name)')],
                ['value' => OrderChannels::BY_STORE_VIEW, 'label' => __('Store view (code)')],
                ['value' => OrderChannels::BY_PAYMENT_METHOD, 'label' => __('Payment method (code)')],
                ['value' => OrderChannels::BY_ORDER_FIELD, 'label' => __('Order field')],
            ]);
        }

        return parent::_toHtml();
    }
}
