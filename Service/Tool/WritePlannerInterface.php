<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Tool;

/**
 * For writes whose arguments alone do not identify what the admin will change.
 */
interface WritePlannerInterface
{
    /**
     * Return null only for an action that does not use a plan.
     *
     * @param array<string, mixed> $input
     */
    public function planWrite(array $input): ?PlannedWrite;
}
