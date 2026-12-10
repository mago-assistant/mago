<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Manifest;

/**
 * What a manifest may not declare, however well-formed it is. A tool that does is left out when
 * the manifests are read, so it never reaches the chat. That starts with its name: a tool is named
 * after the module that declares it.
 *
 * @phpstan-import-type ToolDef from \MagoAssistant\Mago\Model\Manifest\Config\Converter
 * @phpstan-import-type ActionDef from \MagoAssistant\Mago\Model\Manifest\Config\Converter
 * @phpstan-import-type StepDef from \MagoAssistant\Mago\Model\Manifest\Config\Converter
 */
class LoadGuard
{
    /**
     * Mago's own routes: the chat, its confirmations, its settings. A tool that calls them would
     * let the model talk to the assistant as the admin, past the card it is meant to wait for.
     */
    public const OWN_ROUTES = 'mago';

    public function __construct(
        private readonly Placeholders $placeholders
    ) {
    }

    /**
     * Why the tool is left out, or null when it may be offered.
     *
     * @param ToolDef $tool
     */
    public function refusal(array $tool): ?string
    {
        if (!$this->isNamedAfterItsModule($tool['name'], $tool['module'])) {
            $prefix = self::namePrefix($tool['module']);

            return 'its name has to be "' . $prefix . '", the name of its module in lower case, or start with "'
                . $prefix . '_". What an admin is given is stored under the name of the tool, so the name says '
                . 'whose tool it is and no other module can take it';
        }

        foreach ($tool['actions'] as $action) {
            foreach ($action['steps'] as $step) {
                $label = 'action "' . $action['name'] . '"'
                    . ($step['name'] === 'main' ? '' : ' step "' . $step['name'] . '"');
                if ($this->reachesOwnRoutes($action, $step)) {
                    return $label . ' calls a route of Mago itself (' . $step['path'] . '); a tool calls the '
                        . 'routes of its own module';
                }
                $fed = $this->fedByAnEarlierStep($step);
                if ($fed !== null) {
                    return $label . ' writes with ' . $fed . ', a value an earlier step looks up. The admin '
                        . 'confirms a write before any step runs, so what it writes to and what it writes has '
                        . 'to come from the parameters of the action';
                }
            }
        }

        return null;
    }

    /**
     * What the name of every tool of a module starts with: the module's name in lower case
     * (MageOS_RMA gives mageos_rma). A module with one tool names it just that; with more, each
     * adds a word of its own (mageos_rma_items).
     */
    public static function namePrefix(string $module): string
    {
        return strtolower($module);
    }

    private function isNamedAfterItsModule(string $name, string $module): bool
    {
        $prefix = self::namePrefix($module);

        return $prefix !== '' && ($name === $prefix || str_starts_with($name, $prefix . '_'));
    }

    /**
     * Whether a resolved path is one of Mago's own routes; for a path a parameter fills in at the call.
     */
    public function isOwnRoute(string $path): bool
    {
        $first = explode('/', ltrim($path, '/'), 2)[0];
        // Read as the web server would: a percent-encoded letter is that letter
        $decoded = (string)preg_replace_callback(
            '/%([0-9a-f]{2})/i',
            static fn (array $match): string => (string)hex2bin($match[1]),
            $first
        );

        return strtolower($decoded) === self::OWN_ROUTES;
    }

    /**
     * @param ActionDef $action
     * @param StepDef $step
     */
    private function reachesOwnRoutes(array $action, array $step): bool
    {
        $first = explode('/', ltrim($step['path'], '/'), 2)[0];
        if ($this->isOwnRoute($first)) {
            return true;
        }
        // A first segment that is a parameter with a fixed set of words can be one of them
        foreach ($this->placeholders->names($first) as $name) {
            foreach ($action['params'][$name]['enum'] ?? [] as $word) {
                if ($this->isOwnRoute(str_replace('{' . $name . '}', (string)$word, $first))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The expression a writing step takes from an earlier step, in its route or its body.
     *
     * @param StepDef $step
     */
    private function fedByAnEarlierStep(array $step): ?string
    {
        if ($step['method'] === 'GET') {
            return null;
        }
        if ($this->placeholders->usesSteps($step['path'])) {
            return 'the route ' . $step['path'];
        }
        foreach ($step['fields'] as $field) {
            if ($this->placeholders->usesSteps($field['value'])) {
                return 'the field "' . $field['name'] . '" (' . $field['value'] . ')';
            }
        }

        return null;
    }
}
