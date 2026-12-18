<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use MagoAssistant\Mago\Api\Job\ItemStatus;

class ItemStatusOptions implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return array_map(
            static fn (ItemStatus $status): array => ['value' => $status->value, 'label' => $status->label()],
            ItemStatus::cases()
        );
    }
}
