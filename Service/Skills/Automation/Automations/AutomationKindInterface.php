<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Automation\Automations;

/**
 * One kind of automation as the chat offers it: the action that creates it and what its card says
 * about what it may do
 */
interface AutomationKindInterface
{
    public function getType(): string;

    public function getActionName(): string;

    public function getDescription(): string;

    /**
     * @return array<string, array<string, mixed>> The parameters of this kind, beyond the common ones
     */
    public function getParameterSchema(): array;

    /**
     * What the card says it will and will not do on its own
     */
    /**
     * @param array<string, mixed> $params The automation as asked for
     */
    public function getSafetyLine(int $maxChangesPerRun, array $params): string;
}
