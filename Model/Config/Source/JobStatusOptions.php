<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use MagoAssistant\Mago\Api\Job\JobStatus;

class JobStatusOptions implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return array_map(
            static fn (JobStatus $status): array => ['value' => $status->value, 'label' => $status->label()],
            JobStatus::cases()
        );
    }
}
