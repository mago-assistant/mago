<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Tool;

use MagoAssistant\Mago\Api\Acl;
use MagoAssistant\Mago\Api\Tool\ActionScopedToolInterface;
use MagoAssistant\Mago\Api\Tool\AvailabilityAwareToolInterface;
use MagoAssistant\Mago\Api\Tool\OptInToolInterface;
use MagoAssistant\Mago\Api\Tool\ToolInterface;
use MagoAssistant\Mago\Api\Tool\ToolProviderInterface;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Skills\PermissionChecker;

class ToolRegistry
{
    private const PROVIDER_LOG_CONTEXT = 'ToolProvider';

    /** @var ToolInterface[] */
    private array $tools;

    /** @var array<string, array<string, mixed>> Unfiltered parameter schema per tool name */
    private array $schemaCache = [];

    /** @var array<string, string[]> Read-only action names per tool name */
    private array $readActionsCache = [];

    /**
     * Tools listed in di.xml come first; a provider's tool with a name that is already taken is
     * left out, so a module cannot shadow a built-in tool through a manifest.
     *
     * @param PermissionChecker|null $permissionChecker
     * @param ToolInterface[] $tools
     * @param ToolProviderInterface[] $providers
     */
    public function __construct(
        private readonly ?PermissionChecker $permissionChecker = null,
        array $tools = [],
        array $providers = [],
        private readonly ?ErrorReporter $errorReporter = null
    ) {
        // The tools listed in di.xml are kept as they were; a provider only adds names not taken yet
        $taken = [];
        foreach ($tools as $tool) {
            $taken[$tool->getName()] = true;
        }
        foreach ($providers as $provider) {
            foreach ($this->provided($provider) as $tool) {
                if (!isset($taken[$tool->getName()])) {
                    $taken[$tool->getName()] = true;
                    $tools[] = $tool;
                }
            }
        }

        $this->tools = array_filter(
            $tools,
            static fn (ToolInterface $tool): bool => !$tool instanceof AvailabilityAwareToolInterface
                || $tool->isAvailable()
        );
    }

    /**
     * What a provider offers. The registry is built for every chat request, the Skills grid and
     * the panel, and a provider is code from elsewhere: one that throws, or hands back something
     * that is not a tool, loses its own tools and nothing else; what it threw is logged.
     *
     * @return ToolInterface[]
     */
    private function provided(ToolProviderInterface $provider): array
    {
        try {
            $tools = $provider->getTools();
        } catch (\Throwable $exception) {
            $this->report($exception);

            return [];
        }

        return array_filter($tools, static fn (mixed $tool): bool => $tool instanceof ToolInterface);
    }

    /**
     * A log that cannot be written must not take the registry down with it.
     */
    private function report(\Throwable $exception): void
    {
        try {
            $this->errorReporter?->log(self::PROVIDER_LOG_CONTEXT, $exception);
        } catch (\Throwable) {
            return;
        }
    }

    /**
     * Get all registered tools that are available on this store (regardless of enabled state)
     *
     * @return ToolInterface[]
     */
    public function getAllTools(): array
    {
        return $this->tools;
    }

    /**
     * Get a tool by name (from all registered tools)
     */
    public function getToolByName(string $name): ?ToolInterface
    {
        foreach ($this->tools as $tool) {
            if ($tool->getName() === $name) {
                return $tool;
            }
        }
        return null;
    }

    /**
     * Get all enabled tools (filtered by DB permission check for a given admin user)
     *
     * @return ToolInterface[]
     */
    public function getEnabledTools(?int $adminUserId = null): array
    {
        $enabled = [];
        foreach ($this->tools as $tool) {
            if (!$this->isToolAvailable($tool, $adminUserId)) {
                continue;
            }
            $enabled[$tool->getName()] = $tool;
        }
        return $enabled;
    }

    /**
     * Get tool definitions for AI provider
     *
     * @param int|null $adminUserId
     * @return array<int, array<string, mixed>>
     */
    public function getToolDefinitions(?int $adminUserId = null): array
    {
        $definitions = [];
        foreach ($this->getEnabledTools($adminUserId) as $tool) {
            $definitions[] = $this->getToolDefinition($tool, $adminUserId);
        }
        return $definitions;
    }

    /**
     * Definition of one tool as the given admin user may use it.
     *
     * A user without write access to a mixed tool gets a definition narrowed to
     * the read-only actions: the action enum, and for action-scoped tools also
     * the description and the parameters, so denied write actions are not
     * advertised to the model at all. A tool without read actions is left whole.
     *
     * @param ToolInterface $tool
     * @param int|null $adminUserId
     * @return array{name: string, description: string, parameters: array<string, mixed>}
     */
    public function getToolDefinition(ToolInterface $tool, ?int $adminUserId): array
    {
        $description = $tool->getDescription();
        $schema = $this->getSchema($tool);

        if (!$tool->isReadOnly() && !$this->hasWriteAccess($tool, $adminUserId)) {
            $readActions = $this->getReadActionNames($tool);
            if ($readActions !== []) {
                if ($tool instanceof ActionScopedToolInterface) {
                    $description = $tool->getDescriptionForActions($readActions);
                    $schema = $tool->getParameterSchemaForActions($readActions);
                } elseif (isset($schema['properties']['action']['enum'])) {
                    $schema['properties']['action']['enum'] = $readActions;
                }
            }
        }

        return [
            'name' => $tool->getName(),
            'description' => $description,
            'parameters' => $schema,
        ];
    }

    /**
     * Get a tool by name (from enabled tools only)
     *
     * @param string $name
     * @param int|null $adminUserId
     * @return ToolInterface|null
     */
    public function getTool(string $name, ?int $adminUserId = null): ?ToolInterface
    {
        $tool = $this->getToolByName($name);
        if ($tool === null || !$this->isToolAvailable($tool, $adminUserId)) {
            return null;
        }
        return $tool;
    }

    /**
     * Whether a specific invocation (tool + input) is allowed for the admin user.
     * A missing user id routes through the ACL fallback instead of allowing everything.
     *
     * @param ToolInterface $tool
     * @param array<string, mixed> $input
     * @param int|null $adminUserId
     * @return bool
     */
    public function isCallAllowed(ToolInterface $tool, array $input, ?int $adminUserId): bool
    {
        if ($this->permissionChecker === null) {
            return !$tool instanceof OptInToolInterface;
        }
        $action = $tool->isReadOnlyAction($input) ? 'read' : 'write';
        if ($tool instanceof OptInToolInterface) {
            return $this->permissionChecker->isExplicitlyAllowed($adminUserId ?? 0, $tool->getName(), $action);
        }
        return $this->permissionChecker->isAllowed($adminUserId ?? 0, $tool->getName(), $action);
    }

    /**
     * Whether the admin user holds a write grant for the tool. For a per-user tool and for one that
     * is off until granted only an explicit row counts. An ungranted per-user tool is advertised
     * with its read actions alone when it has any; a write-only one keeps its actions so the
     * refusal can be relayed (#220).
     *
     * @param ToolInterface $tool
     * @param int|null $adminUserId
     * @return bool
     */
    public function hasWriteAccess(ToolInterface $tool, ?int $adminUserId): bool
    {
        if ($this->permissionChecker === null) {
            return !$tool instanceof OptInToolInterface;
        }
        if ($this->needsARow($tool)) {
            return $this->permissionChecker->isExplicitlyAllowed($adminUserId ?? 0, $tool->getName(), 'write');
        }
        return $this->permissionChecker->isAllowed($adminUserId ?? 0, $tool->getName(), 'write');
    }

    /**
     * Whether the admin has been given the tool, rather than only seeing it listed. A per-user tool
     * stays in the model's list without a grant so the refusal can be relayed, but the slash
     * legend and the command menu offer only what the admin can run.
     *
     * @param ToolInterface $tool
     * @param int|null $adminUserId
     * @return bool
     */
    public function isGranted(ToolInterface $tool, ?int $adminUserId): bool
    {
        if (!$this->needsARow($tool)) {
            return true;
        }
        if ($this->permissionChecker === null) {
            return !$tool instanceof OptInToolInterface;
        }
        return $this->permissionChecker->isExplicitlyAllowed(
            $adminUserId ?? 0,
            $tool->getName(),
            $this->lowestAction($tool)
        );
    }

    /**
     * Whether only a row of the admin's own under Skills & Permissions gives the tool, and the
     * module-wide assistant grant does not stand in for it.
     */
    private function needsARow(ToolInterface $tool): bool
    {
        return $tool instanceof OptInToolInterface || $tool->getMagentoAcl() === Acl::MAGO_PER_USER;
    }

    /**
     * A tool gated per user (Acl::MAGO_PER_USER) stays in the list without a grant: ToolAccess
     * refuses the call and the model relays that. Hidden, the model answers the question with
     * whatever other tool comes close and presents a guess as the result.
     *
     * A tool that is off until granted (OptInToolInterface) is the other way round: without a row
     * it is left out, so its name, actions and descriptions never reach the model. Without a
     * permission checker there is nothing to grant it with, and it stays out.
     */
    private function isToolAvailable(ToolInterface $tool, ?int $adminUserId): bool
    {
        if ($tool instanceof OptInToolInterface) {
            return $this->permissionChecker !== null && $this->permissionChecker->isExplicitlyAllowed(
                $adminUserId ?? 0,
                $tool->getName(),
                $this->lowestAction($tool)
            );
        }
        if ($this->permissionChecker === null) {
            return true;
        }
        return $this->permissionChecker->isAllowed($adminUserId ?? 0, $tool->getName(), $this->lowestAction($tool));
    }

    /**
     * The grant that opens the tool at all: read when it has a read action, write otherwise
     */
    private function lowestAction(ToolInterface $tool): string
    {
        return $this->supportsReadAction($tool) ? 'read' : 'write';
    }

    /**
     * Whether the tool can be invoked without write permission (fully read-only or mixed skill)
     */
    private function supportsReadAction(ToolInterface $tool): bool
    {
        return $tool->isReadOnly() || $this->getReadActionNames($tool) !== [];
    }

    /**
     * Unfiltered parameter schema, built once per tool per request
     *
     * @param ToolInterface $tool
     * @return array<string, mixed>
     */
    private function getSchema(ToolInterface $tool): array
    {
        $name = $tool->getName();
        if (!array_key_exists($name, $this->schemaCache)) {
            $this->schemaCache[$name] = $tool->getParameterSchema();
        }
        return $this->schemaCache[$name];
    }

    /**
     * Names of the tool's read-only actions, derived once per tool per request
     *
     * @param ToolInterface $tool
     * @return string[]
     */
    private function getReadActionNames(ToolInterface $tool): array
    {
        $name = $tool->getName();
        if (!array_key_exists($name, $this->readActionsCache)) {
            $readActions = [];
            $enum = $this->getSchema($tool)['properties']['action']['enum'] ?? [];
            foreach (is_array($enum) ? $enum : [] as $actionName) {
                if ($tool->isReadOnlyAction(['action' => $actionName])) {
                    $readActions[] = $actionName;
                }
            }
            $this->readActionsCache[$name] = $readActions;
        }
        return $this->readActionsCache[$name];
    }
}
