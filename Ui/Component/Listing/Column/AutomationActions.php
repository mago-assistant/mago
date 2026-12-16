<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Ui\Component\Listing\Column;

use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;

class AutomationActions extends Column
{
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly UrlInterface $urlBuilder,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    public function prepareDataSource(array $dataSource): array
    {
        $name = (string)$this->getData('name');
        $dataSource['data']['items'] = array_map(
            fn (array $item): array => isset($item['entity_id'])
                ? [$name => ['view' => [
                    'href' => $this->urlBuilder->getUrl('mago/automations/view', ['id' => $item['entity_id']]),
                    'label' => __('View'),
                ]]] + $item
                : $item,
            $dataSource['data']['items'] ?? []
        );

        return $dataSource;
    }
}
