<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Memory;

use Magento\Framework\AuthorizationInterface;
use MagoAssistant\Mago\Api\Ai\PromptContributorInterface;

/**
 * Tells the model the report defaults this admin saved. Filling an omitted input is not enough on its own: some
 * models send every parameter, and would send the documented default of 5 where the admin saved 20. Asked on
 * every turn, so a reopened conversation always gets the current value, never the one from when it started.
 */
class MemoryPromptContribution implements PromptContributorInterface
{
    public function __construct(
        private readonly AdminMemory $adminMemory,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    public function contribute(?int $conversationId, int $adminUserId): string
    {
        if (!$this->adminMemory->isEnabled($adminUserId)) {
            return '';
        }

        $lines = [];
        foreach ($this->adminMemory->saved($adminUserId) as $key => $value) {
            $definition = AdminMemory::DEFINITIONS[$key];
            // Checked on every use: a role that lost the report keeps the value but is not told about it
            if (!$this->authorization->isAllowed($definition['acl'])) {
                continue;
            }
            $lines[] = sprintf(
                '- %s: %d %s, the %s of %s %s',
                $definition['label'],
                $value,
                $definition['unit'],
                $definition['param'],
                $definition['tool'],
                $definition['action']
            );
        }
        if ($lines === []) {
            return '';
        }

        return "Defaults this administrator saved in My Memory:\n" . implode("\n", $lines) . "\n"
            . 'Send the saved value in that input, and say in the answer that it is their saved value. When they '
            . 'name another value in their request, use that one for this answer only; it is not saved.';
    }
}
