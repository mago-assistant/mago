<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Ui\Component\Listing\Column;

use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Service\Job\ChangeSummary;

class ChangeSummaryColumn extends Column
{
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly ChangeSummary $changeSummary,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    public function prepareDataSource(array $dataSource): array
    {
        $name = (string)$this->getData('name');
        $dataSource['data']['items'] = array_map(
            fn (array $item): array => [$name => $this->changeSummary->summarise(
                $item[$name] ?? null,
                ChangeSummary::MAX_VALUE_LENGTH,
                ItemStatus::tryFrom((string)($item['status'] ?? ''))?->isWritten() ?? true
            )] + $item,
            $dataSource['data']['items'] ?? []
        );

        return $dataSource;
    }
}
