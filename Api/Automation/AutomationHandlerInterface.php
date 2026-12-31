<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Automation;

/**
 * Runs one type of automation. Register a handler under its type in the handlers argument of
 * MagoAssistant\Mago\Service\Automation\AutomationHandlerPool.
 *
 * run() is called as the automation's admin: every Magento permission check inside it answers for
 * that admin. It must not change anything an unattended run is not meant to change; a run that would
 * do more returns RunStatus::NeedsAttention and changes nothing.
 *
 * @api
 */
interface AutomationHandlerInterface
{
    /**
     * Check a definition before it is saved, and return it normalised
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     * @throws AutomationException
     */
    public function normalise(array $definition): array;

    /**
     * What the automation does, in one sentence for the admin
     *
     * @param array<string, mixed> $definition
     */
    public function describe(array $definition): string;

    /**
     * The Magento ACL resources the owner must hold, checked when it is created and before every run
     *
     * @param array<string, mixed> $definition
     * @return list<string>
     */
    public function getRequiredAclResources(array $definition): array;

    public function run(Automation $automation): RunResult;
}
