<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Config\Source;

use MageOS\AiBase\Model\Config\Source\ConfiguredService;

/**
 * The AI services field assist can run on: the chat's own service, or any configured one
 */
class InlineAiService extends ConfiguredService
{
    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function toOptionArray(): array
    {
        return array_merge(
            [['value' => '', 'label' => (string)__('Same as chat')]],
            $this->getConfiguredOptions()
        );
    }
}
