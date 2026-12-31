<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills;

use Magento\Framework\AuthorizationInterface;
use MagoAssistant\Mago\Api\Skill\AdminAwareValidatingActionInterface;
use MagoAssistant\Mago\Api\Skill\ValidatingActionInterface;
use MagoAssistant\Mago\Api\Tool\AdminAwareValidatingToolInterface;
use MagoAssistant\Mago\Api\Tool\ValidatingToolInterface;
use MagoAssistant\Mago\Api\Skill\ActionInterface;
use MagoAssistant\Mago\Api\Skill\CautionedActionInterface;
use MagoAssistant\Mago\Api\Skill\ConditionallyIrreversibleActionInterface;
use MagoAssistant\Mago\Api\Skill\ExportableActionInterface;
use MagoAssistant\Mago\Api\Skill\IrreversibleActionInterface;
use MagoAssistant\Mago\Api\Acl;
use MagoAssistant\Mago\Api\Tool\ActionAclAwareToolInterface;
use MagoAssistant\Mago\Api\Tool\ActionScopedToolInterface;
use MagoAssistant\Mago\Api\Tool\ExportableToolInterface;
use MagoAssistant\Mago\Api\Tool\HighImpactToolInterface;
use MagoAssistant\Mago\Api\Tool\IrreversibleToolInterface;
use MagoAssistant\Mago\Service\Export\ExportRefusedException;
use MagoAssistant\Mago\Service\Tool\PlannedWrite;
use MagoAssistant\Mago\Service\Tool\WritePlannerInterface;

abstract class AbstractSkill implements
    ActionScopedToolInterface,
    IrreversibleToolInterface,
    HighImpactToolInterface,
    WritePlannerInterface,
    ValidatingToolInterface,
    AdminAwareValidatingToolInterface,
    ActionAclAwareToolInterface,
    ExportableToolInterface
{
    /** @var ActionInterface[] */
    private readonly array $actions;

    /**
     * @param ActionInterface[] $actions
     */
    public function __construct(
        private readonly AuthorizationInterface $authorization,
        array $actions = []
    ) {
        $this->actions = $actions;
    }

    abstract public function getName(): string;

    abstract protected function getBaseDescription(): string;

    public function getDescription(): string
    {
        return $this->buildDescription($this->actions);
    }

    public function getDescriptionForActions(array $actionNames): string
    {
        return $this->buildDescription($this->selectActions($actionNames));
    }

    public function getParameterSchema(): array
    {
        return $this->buildParameterSchema($this->actions);
    }

    public function getParameterSchemaForActions(array $actionNames): array
    {
        return $this->buildParameterSchema($this->selectActions($actionNames));
    }

    /**
     * @param ActionInterface[] $actions
     */
    private function buildDescription(array $actions): string
    {
        $parts = [];
        foreach ($actions as $action) {
            $parts[] = '"' . $action->getName() . '" (' . $action->getDescription() . ')';
        }

        return $this->getBaseDescription() . ' Actions: ' . implode(', ', $parts) . '.';
    }

    /**
     * @param ActionInterface[] $actions
     * @return array<string, mixed>
     */
    private function buildParameterSchema(array $actions): array
    {
        $actionNames = [];
        $properties = [];

        foreach ($actions as $action) {
            $actionNames[] = $action->getName();
            foreach ($action->getParameterSchema() as $paramName => $paramSchema) {
                if (!isset($properties[$paramName])) {
                    $properties[$paramName] = $paramSchema;
                }
            }
        }

        $properties = array_merge(
            [
                'action' => [
                    'type' => 'string',
                    'enum' => $actionNames,
                    'description' => 'The action to perform',
                ],
            ],
            $properties
        );

        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => ['action'],
        ];
    }

    /**
     * Registered actions whose name is in the given list, in registration order
     *
     * @param string[] $actionNames
     * @return ActionInterface[]
     */
    private function selectActions(array $actionNames): array
    {
        $selected = [];
        foreach ($this->actions as $action) {
            if (in_array($action->getName(), $actionNames, true)) {
                $selected[] = $action;
            }
        }

        return $selected;
    }

    public function execute(array $params): array
    {
        $actionName = $params['action'] ?? '';
        $action = $this->actions[$actionName] ?? null;

        if (!$action) {
            return ['error' => 'Unknown action: ' . $actionName];
        }

        if (!$this->isAllowed($params, $action)) {
            return ['error' => 'You do not have permission to access this data'];
        }

        return $action->execute($params, (int)($params['_admin_user_id'] ?? 0));
    }

    public function planWrite(array $input, array $earlier = []): ?PlannedWrite
    {
        $action = $this->actions[$input['action'] ?? ''] ?? null;
        if (!$action instanceof WritePlannerInterface) {
            return null;
        }

        return $this->isAllowed($input, $action)
            ? $action->planWrite($input, $earlier)
            : PlannedWrite::refused('You do not have permission to access this data');
    }

    public function isExportableAction(array $input): bool
    {
        $action = $this->actions[$input['action'] ?? ''] ?? null;

        return $action instanceof ExportableActionInterface && $action->isReadOnly();
    }

    public function getExportTitle(array $input): string
    {
        return $this->exportableAction($input)->getExportTitle($input);
    }

    public function countExportRows(array $input): int
    {
        $action = $this->exportableAction($input);
        if (!$this->isAllowed($input, $action)) {
            throw new ExportRefusedException('You do not have permission to access this data');
        }

        return $action->countExportRows($input, (int)($input['_admin_user_id'] ?? 0));
    }

    public function getExportColumns(array $input): array
    {
        return $this->exportableAction($input)->getExportColumns();
    }

    public function exportRows(array $input, int $maxRows): iterable
    {
        $action = $this->exportableAction($input);
        if (!$this->isAllowed($input, $action)) {
            throw new ExportRefusedException('You do not have permission to access this data');
        }

        return $action->exportRows($input, (int)($input['_admin_user_id'] ?? 0), $maxRows);
    }

    /**
     * ToolAccess decides this before a call gets here through the chat or the export; this is the
     * same rule for callers that reach the action directly (mago:tool:verify): the skill's resource
     * and the action's must both allow it, an empty declaration allows nobody, and the per-user
     * sentinel is not Magento's to answer.
     *
     * @param array<array-key, mixed> $params
     */
    private function isAllowed(array $params, ActionInterface $action): bool
    {
        foreach ([$this->getMagentoAcl($params), $action->getAclResource()] as $acl) {
            if ($acl === '' || ($acl !== null && $acl !== Acl::MAGO_PER_USER && !$this->authorization->isAllowed($acl))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<array-key, mixed> $input
     */
    private function exportableAction(array $input): ExportableActionInterface
    {
        $action = $this->actions[$input['action'] ?? ''] ?? null;
        if (!$action instanceof ExportableActionInterface || !$this->isExportableAction($input)) {
            throw new ExportRefusedException('This result cannot be downloaded.');
        }

        return $action;
    }

    public function getActionAcl(array $input): ?string
    {
        $actionName = $input['action'] ?? '';
        $action = is_string($actionName) ? ($this->actions[$actionName] ?? null) : null;

        return $action?->getAclResource();
    }

    public function findRefusal(array $input): ?array
    {
        $action = $this->actions[$input['action'] ?? ''] ?? null;

        return $action instanceof ValidatingActionInterface ? $action->findRefusal($input) : null;
    }

    public function findRefusalFor(array $input, int $adminUserId): ?array
    {
        $action = $this->actions[$input['action'] ?? ''] ?? null;
        if ($action instanceof AdminAwareValidatingActionInterface) {
            return $action->findRefusalFor($input, $adminUserId);
        }

        return $this->findRefusal($input);
    }

    public function isReadOnly(): bool
    {
        foreach ($this->actions as $action) {
            if (!$action->isReadOnly()) {
                return false;
            }
        }

        return true;
    }

    public function isReadOnlyAction(array $input): bool
    {
        $actionName = $input['action'] ?? '';
        if ($actionName && isset($this->actions[$actionName])) {
            return $this->actions[$actionName]->isReadOnly();
        }

        return $this->isReadOnly();
    }

    public function isIrreversibleAction(array $input): bool
    {
        return $this->irreversibleAction($input) !== null;
    }

    public function getImpacts(array $input, int $adminUserId): array
    {
        $action = $this->irreversibleAction($input);

        return $action ? array_values($action->getImpacts($input, $adminUserId)) : [];
    }

    public function getCautions(array $input, int $adminUserId): array
    {
        $action = $this->actions[$input['action'] ?? ''] ?? null;

        return $action instanceof CautionedActionInterface
            ? array_values($action->getCautions($input, $adminUserId))
            : [];
    }

    /**
     * The action named in $input, when it declares itself irreversible
     */
    private function irreversibleAction(array $input): ?IrreversibleActionInterface
    {
        $action = $this->actions[$input['action'] ?? ''] ?? null;
        if (!$action instanceof IrreversibleActionInterface) {
            return null;
        }
        if ($action instanceof ConditionallyIrreversibleActionInterface && !$action->isIrreversible($input)) {
            return null;
        }

        return $action;
    }

    public function getInstructions(): string
    {
        $parts = [];
        $base = $this->getBaseInstructions();
        if ($base) {
            $parts[] = $base;
        }
        foreach ($this->actions as $action) {
            $inst = $action->getInstructions();
            if ($inst) {
                $parts[] = '## ' . $action->getName() . "\n" . $inst;
            }
        }
        return implode("\n\n", $parts);
    }

    public function getFieldClassification(string $action = ''): array
    {
        $target = $this->actions[$action] ?? null;

        // Unknown action: nothing is declared, so the filter strips every scalar (fail closed).
        return $target ? $target->getFieldClassification() : [];
    }

    public function getMagentoAcl(array $input = []): string
    {
        return '';
    }

    protected function getBaseInstructions(): string
    {
        return '';
    }
}
