<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Automation\Automations;

use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Api\Skill\ActionInterface;
use MagoAssistant\Mago\Model\Automation\AutomationRepositoryInterface;
use MagoAssistant\Mago\Service\Automation\AutomationHandlerPool;
use MagoAssistant\Mago\Service\Automation\AutomationTypes;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Skills\Automation\Automations as AutomationsSkill;

class ListAutomationsAction implements ActionInterface
{
    public function __construct(
        private readonly AutomationRepositoryInterface $automations,
        private readonly AutomationHandlerPool $handlerPool,
        private readonly AutomationTypes $types
    ) {
    }

    public function getName(): string
    {
        return 'list_automations';
    }

    public function getDescription(): string
    {
        return 'The automations of this admin, with what they do, when, and whether they are active';
    }

    public function getParameterSchema(): array
    {
        return [];
    }

    public function getAclResource(): ?string
    {
        return AutomationsSkill::ACL_VIEW;
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function getFieldClassification(): array
    {
        return [
            'automations' => [PiiClass::PUBLIC],
            'automation_id' => [PiiClass::PUBLIC],
            'name' => [PiiClass::PUBLIC],
            'kind' => [PiiClass::PUBLIC],
            'does' => [PiiClass::PUBLIC],
            'when' => [PiiClass::PUBLIC],
            'status' => [PiiClass::PUBLIC],
            'paused_because' => [PiiClass::PUBLIC],
        ];
    }

    public function getInstructions(): string
    {
        return '';
    }

    public function execute(array $params, int $adminUserId): array
    {
        return ['automations' => array_map($this->row(...), $this->automations->forOwner($adminUserId))];
    }

    /**
     * @return array<string, int|string>
     */
    private function row(Automation $automation): array
    {
        return array_filter([
            'automation_id' => $automation->id,
            'name' => $automation->name,
            'kind' => $this->types->label($automation->type),
            'does' => $this->handlerPool->get($automation->type)?->describe($automation->definition) ?? '',
            'when' => $automation->schedule->describe(),
            'status' => $automation->status->value,
            'paused_because' => $automation->statusMessage,
        ], static fn (int|string $value): bool => $value !== '');
    }
}
