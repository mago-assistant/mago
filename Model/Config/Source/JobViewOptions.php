<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use MagoAssistant\Mago\Model\Job\JobView;

class JobViewOptions implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return array_map(
            static fn (JobView $view): array => ['value' => $view->value, 'label' => $view->label()],
            JobView::cases()
        );
    }
}
