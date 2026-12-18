<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Ui\Component\Listing\Column;

use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;

/**
 * A count of things that wait for an admin: empty when nothing does, a badge when something does
 */
class AttentionColumn extends Column
{
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    public function prepareDataSource(array $dataSource): array
    {
        $name = (string)$this->getData('name');
        $dataSource['data']['items'] = array_map(
            static fn (array $item): array => [$name => (int)($item[$name] ?? 0) === 0
                ? ''
                : sprintf(
                    '<span class="mago-attention-badge%s">%d</span>',
                    (int)($item['failed_items'] ?? 0) + (int)($item['unverified_items'] ?? 0) === 0 ? ' is-approval' : '',
                    (int)$item[$name]
                )] + $item,
            $dataSource['data']['items'] ?? []
        );

        return $dataSource;
    }
}
