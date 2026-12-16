<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Inline;

use MagoAssistant\Mago\Api\Tool\ActionScopedToolInterface;
use MagoAssistant\Mago\Api\Tool\ToolInterface;
use MagoAssistant\Mago\Service\Skills\Form\FieldAssist;
use MagoAssistant\Mago\Service\Tool\ToolRegistry;

/**
 * The tools a field assist turn may use: a short list of read tools (configurable in di.xml), cut
 * down to their read actions, plus field_assist to propose values with. A smaller list is a smaller
 * prompt, which is what keeps the first token of an inline answer quick. Nothing in it writes: a
 * field assist turn only ever proposes, and the administrator applies.
 */
class InlineToolSet
{
    private const PAGE_FORM = 'page_form';

    /**
     * @param string[] $allowedToolNames
     */
    public function __construct(
        private readonly FieldAssist $fieldAssist,
        private readonly array $allowedToolNames = []
    ) {
    }

    public function isAllowed(string $toolName): bool
    {
        return in_array($toolName, $this->allowedToolNames, true);
    }

    /**
     * @param array<int, array<string, mixed>> $definitions What the registry offers this admin
     * @return array<int, array<string, mixed>>
     */
    public function restrictDefinitions(array $definitions, ToolRegistry $registry, ?int $adminUserId): array
    {
        $restricted = array_values(array_filter(array_map(
            fn (array $definition): ?array => $this->readOnlyDefinition($definition, $registry),
            array_filter($definitions, fn (array $definition): bool => $this->isAllowed((string)$definition['name']))
        )));

        return $this->canPropose($registry, $adminUserId)
            ? [...$restricted, $registry->getToolDefinition($this->fieldAssist, $adminUserId)]
            : $restricted;
    }

    /**
     * @param ToolInterface[] $tools
     * @return ToolInterface[]
     */
    public function restrictTools(array $tools): array
    {
        return array_filter($tools, fn (ToolInterface $tool): bool => $this->isAllowed($tool->getName()));
    }

    /**
     * Staging a value is a write to the form, so field_assist follows the admin's write access to
     * page_form: the role's assistant_write resource, or their own row under Skills & Permissions.
     */
    public function canPropose(ToolRegistry $registry, ?int $adminUserId): bool
    {
        $pageForm = $registry->getTool(self::PAGE_FORM, $adminUserId);

        return $pageForm !== null && $registry->hasWriteAccess($pageForm, $adminUserId);
    }

    public function getFieldAssist(): FieldAssist
    {
        return $this->fieldAssist;
    }

    /**
     * @param array<string, mixed> $definition
     * @return array<string, mixed>|null null when the tool has no read action at all
     */
    private function readOnlyDefinition(array $definition, ToolRegistry $registry): ?array
    {
        $tool = $registry->getToolByName((string)$definition['name']);
        if ($tool === null || $tool->isReadOnly()) {
            return $definition;
        }

        $readActions = $this->readActionNames($definition, $tool);
        if ($readActions === []) {
            return null;
        }

        if ($tool instanceof ActionScopedToolInterface) {
            return [
                'name' => $definition['name'],
                'description' => $tool->getDescriptionForActions($readActions),
                'parameters' => $tool->getParameterSchemaForActions($readActions),
            ];
        }

        $definition['parameters']['properties']['action']['enum'] = $readActions;

        return $definition;
    }

    /**
     * @param array<string, mixed> $definition
     * @return string[]
     */
    private function readActionNames(array $definition, ToolInterface $tool): array
    {
        $actions = $definition['parameters']['properties']['action']['enum'] ?? [];

        return array_values(array_filter(
            is_array($actions) ? $actions : [],
            static fn (mixed $action): bool => is_string($action) && $tool->isReadOnlyAction(['action' => $action])
        ));
    }
}
