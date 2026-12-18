<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Automation\Automations;

use MagoAssistant\Mago\Api\Skill\CautionedActionInterface;
use MagoAssistant\Mago\Api\Skill\ValidatingActionInterface;
use MagoAssistant\Mago\Model\Automation\AutomationRepositoryInterface;
use MagoAssistant\Mago\Service\Acl\AdminNames;
use MagoAssistant\Mago\Service\Automation\AutomationControl;
use MagoAssistant\Mago\Service\Automation\AutomationCreator;
use MagoAssistant\Mago\Service\Privacy\PiiClass;

/**
 * Pause, resume, delete or run one of the admin's own automations
 */
class ChangeAutomationAction implements CautionedActionInterface, ValidatingActionInterface
{
    public const OPERATIONS = ['pause', 'resume', 'delete', 'run_now'];

    public function __construct(
        private readonly AutomationRepositoryInterface $automations,
        private readonly AutomationControl $control,
        private readonly AdminNames $adminNames
    ) {
    }

    public function getName(): string
    {
        return 'change_automation';
    }

    public function getDescription(): string
    {
        return 'Pause, resume, delete or run now one of the admin\'s automations, by automation_id';
    }

    public function getParameterSchema(): array
    {
        return [
            'automation_id' => ['type' => 'integer', 'description' => 'From list_automations'],
            'operation' => ['type' => 'string', 'enum' => self::OPERATIONS],
        ];
    }

    public function getAclResource(): ?string
    {
        return AutomationCreator::ACL_MANAGE;
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function getFieldClassification(): array
    {
        return ['success' => [PiiClass::PUBLIC], 'error' => [PiiClass::PUBLIC], 'message' => [PiiClass::PUBLIC]];
    }

    public function getInstructions(): string
    {
        return '';
    }

    public function findRefusal(array $params): ?array
    {
        $refusal = $this->refusal($params, isset($params['_admin_user_id']) ? (int)$params['_admin_user_id'] : null);

        return $refusal === null ? null : ['error' => $refusal];
    }

    public function getCautions(array $params, int $adminUserId): array
    {
        $automation = $this->automations->getById((int)($params['automation_id'] ?? 0));
        if ($automation === null) {
            return [];
        }

        return [match ((string)($params['operation'] ?? '')) {
            'pause' => sprintf('Pauses "%s": it does not run until it is resumed.', $automation->name),
            'resume' => sprintf('Resumes "%s" from its next scheduled time: %s.', $automation->name, $automation->schedule->describe()),
            'delete' => sprintf('Deletes "%s". Its earlier runs and the conversations and jobs they created are kept.', $automation->name),
            default => sprintf('Runs "%s" within a minute, then it carries on with its schedule.', $automation->name),
        }];
    }

    public function execute(array $params, int $adminUserId): array
    {
        $refusal = $this->refusal($params, $adminUserId);
        if ($refusal !== null) {
            return ['error' => $refusal];
        }

        $automationId = (int)$params['automation_id'];
        $isDone = match ((string)$params['operation']) {
            'pause' => $this->control->pause($automationId, $this->adminNames->username($adminUserId)),
            'resume' => $this->control->resume($automationId) !== null,
            'delete' => $this->control->delete($automationId),
            default => $this->control->runNow($automationId),
        };

        return $isDone
            ? ['success' => true, 'message' => sprintf('Done: %s automation #%d.', str_replace('_', ' ', (string)$params['operation']), $automationId)]
            : ['error' => 'Nothing was done: the automation is already in that state.'];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function refusal(array $params, ?int $adminUserId): ?string
    {
        $automation = $this->automations->getById((int)($params['automation_id'] ?? 0));

        return match (true) {
            !in_array($params['operation'] ?? null, self::OPERATIONS, true) => 'operation must be one of: ' . implode(', ', self::OPERATIONS) . '.',
            $automation === null => 'There is no automation with that id. Use list_automations.',
            $adminUserId !== null && $automation->adminUserId !== $adminUserId => 'That automation belongs to another admin; they can change it, or it can be changed under Stores > Mago Assistant > Automations.',
            default => null,
        };
    }
}
