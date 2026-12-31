<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Ui\Component\Listing\Column;

use Magento\Ui\Component\Listing\Columns\Date;
use MagoAssistant\Mago\Api\Automation\AutomationStatus;

/**
 * The next run, left empty for a paused automation: it has none until it is resumed
 */
class AutomationNextRunColumn extends Date
{
    public function prepareDataSource(array $dataSource): array
    {
        $name = (string)$this->getData('name');
        $dataSource['data']['items'] = array_map(
            static function (array $item) use ($name): array {
                $status = $item[AutomationColumns::RAW_PREFIX . 'status'] ?? $item['status'] ?? '';
                if ($status === AutomationStatus::Paused->value) {
                    unset($item[$name]);
                }

                return $item;
            },
            $dataSource['data']['items'] ?? []
        );

        return parent::prepareDataSource($dataSource);
    }
}
