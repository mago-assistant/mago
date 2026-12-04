<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Api\PanelConfigProviderInterface;

final class FakePanelConfigProvider implements PanelConfigProviderInterface
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(private readonly array $config)
    {
    }

    public function getConfig(): array
    {
        return $this->config;
    }
}
