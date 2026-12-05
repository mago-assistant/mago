<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Manifest;

/**
 * What the model sent for an action, held against what the manifest declares. The model is not
 * trusted: a value is checked against the declared type, enum and item type before any call, and
 * nothing here calls anything.
 *
 * @phpstan-import-type ActionDef from \MagoAssistant\Mago\Model\Manifest\Config\Converter
 * @phpstan-import-type ParamDef from \MagoAssistant\Mago\Model\Manifest\Config\Converter
 * @phpstan-import-type StepDef from \MagoAssistant\Mago\Model\Manifest\Config\Converter
 */
class ParamResolver
{
    /**
     * A value privacy mode has replaced by a token (mago://order_1 or [order_1]). The chat puts the
     * real value back before execute(); before the confirmation card the tool only sees the token.
     */
    private const TOKEN = '/^(mago:\/\/[^\s"\'<>\[\]]+_\d+|\[[^\s"\'<>\[\]]+_\d+\])$/';

    /**
     * The largest whole number a float still represents exactly; beyond it a cast to int is a guess.
     */
    private const MAX_SAFE_INTEGER = 9007199254740992;

    public function __construct(
        private readonly Placeholders $placeholders
    ) {
    }

    /**
     * What the model sent for the action, checked and typed, with the manifest defaults filled in.
     *
     * Null and an empty string mean "not given": an optional parameter is nullable in the schema,
     * so a model that has to send every property sends null. Anything else is a value, 0 and false
     * included, and it replaces the default. A value that is not of the declared type, not one of
     * the declared enum values, or a list whose items are not of the declared item type is refused
     * before any call.
     *
     * @param ActionDef $action
     * @param array<string, mixed> $input
     * @return array{0: array<string, mixed>, 1: ?string} The values and, when refused, why
     */
    public function resolve(array $action, array $input, bool $beforeTokens = false): array
    {
        $values = [];
        foreach ($action['params'] as $name => $param) {
            $raw = $input[$name] ?? null;
            if ($raw === null || $raw === '') {
                $raw = $this->defaultOf($param);
            }
            if ($raw === null) {
                // A parameter in the path of a step that always runs is required: an empty one would
                // leave a hole in the route, after earlier steps may have written
                if ($param['required'] || $param['in'] === 'path' || $this->isInAPath($action, (string)$name, true)) {
                    return [[], 'Parameter "' . $name . '" is required for ' . $action['name']];
                }
                continue;
            }
            if ($beforeTokens && $this->holdsToken($raw)) {
                continue;
            }

            $value = $this->typed($raw, $param['type'], $param['items'] ?? 'string');
            if ($value === null) {
                return [[], 'Parameter "' . $name . '" must be ' . $this->typeName($param)];
            }
            if ($param['enum'] !== [] && !$this->isOneOf($value, $param)) {
                return [[], 'Parameter "' . $name . '" must be one of: ' . implode(', ', $param['enum'])];
            }
            // An empty list is a value for a body field ("no tags"), but as a filter it filters on nothing
            if ($value === [] && $param['required'] && $param['criteria'] !== null) {
                return [[], 'Parameter "' . $name . '" is required for ' . $action['name'] . ' and cannot be empty'];
            }
            // Checked here and not at the call, so no earlier step has written by then
            if ((is_bool($value) || is_array($value)) && $this->isInAPath($action, (string)$name)) {
                return [[], 'Parameter "' . $name . '" is part of the route and must be a single text or number'];
            }
            if ($param['in'] === 'store' && !is_string($value) && !is_int($value)) {
                return [[], 'Parameter "' . $name . '" must be a store code'];
            }
            if ($param['in'] === 'page_size' && $value < 1) {
                // A page size below one is no page size: the manifest default, or the tool's own
                $value = $this->integer($this->defaultOf($param));
                if ($value === null || $value < 1) {
                    continue;
                }
            }
            $values[$name] = $value;
        }

        return [$values, null];
    }

    /**
     * @param ActionDef $action
     * @param bool $alwaysRuns Only steps without a `when`
     */
    private function isInAPath(array $action, string $name, bool $alwaysRuns = false): bool
    {
        foreach ($action['steps'] as $step) {
            if ($alwaysRuns && $step['when'] !== null) {
                continue;
            }
            if (in_array($name, $this->placeholders->names($step['path']), true)) {
                return true;
            }
        }

        return false;
    }

    public function holdsToken(mixed $value): bool
    {
        foreach (is_array($value) ? $value : [$value] as $entry) {
            if (is_string($entry) && preg_match(self::TOKEN, $entry) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The manifest default as the model would have sent it: a list for an array parameter.
     *
     * @param ParamDef $param
     */
    private function defaultOf(array $param): mixed
    {
        if ($param['default'] === null || $param['default'] === '') {
            return null;
        }
        if ($param['type'] !== 'array') {
            return $param['default'];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $param['default'])),
            static fn (string $entry): bool => $entry !== ''
        ));
    }

    /**
     * Defaults the manifest declares that the tool would refuse itself: every call that leaves the
     * parameter out would fail. For mago:tool:verify.
     *
     * @param array<string, ParamDef> $params
     * @return list<string>
     */
    public function invalidDefaults(array $params): array
    {
        $problems = [];
        foreach ($params as $name => $param) {
            $type = $param['type'] === 'array' ? ($param['items'] ?? 'string') : $param['type'];
            foreach ($param['enum'] as $entry) {
                if ($this->typed($entry, $type) === null) {
                    $problems[] = 'enum value "' . $entry . '" of parameter "' . $name . '" is not a value of type '
                        . $type . ', so it can never be sent';
                }
            }
            $default = $this->defaultOf($param);
            if ($default === null) {
                continue;
            }
            $value = $this->typed($default, $param['type'], $param['items'] ?? 'string');
            if ($value === null) {
                $problems[] = 'default="' . $param['default'] . '" of parameter "' . $name . '" is not '
                    . ($param['type'] === 'array' ? $this->typeName($param) : 'a value ' . $this->typeName($param));
            } elseif ($param['enum'] !== [] && !$this->isOneOf($value, $param)) {
                $problems[] = 'default="' . $param['default'] . '" of parameter "' . $name
                    . '" is not one of its enum values';
            }
        }

        return $problems;
    }

    /**
     * @param ParamDef $param
     */
    private function typeName(array $param): string
    {
        return $param['type'] === 'array'
            ? 'a list of ' . ($param['items'] ?? 'string') . ' values'
            : 'of type ' . $param['type'];
    }

    /**
     * Compared as the declared type, so enum="1.0" allows the number 1.
     *
     * @param ParamDef $param
     */
    private function isOneOf(mixed $value, array $param): bool
    {
        $type = $param['type'] === 'array' ? ($param['items'] ?? 'string') : $param['type'];
        $allowed = array_map($this->asText(...), $this->enumOf($param['enum'], $type));
        foreach (is_array($value) ? $value : [$value] as $entry) {
            if (!in_array($this->asText($entry), $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The value as the declared type, or null when it cannot be read as one: a path parameter typed
     * integer must not carry "search" into the route, and a wrong type must not reach a service.
     */
    private function typed(mixed $value, string $type, string $items = 'string'): mixed
    {
        switch ($type) {
            case 'integer':
                return $this->integer($value);
            case 'number':
                if (is_int($value) || (is_float($value) && is_finite($value))) {
                    return $value;
                }
                return is_string($value) && is_numeric($value) && is_finite((float)$value) ? (float)$value : null;
            case 'boolean':
                if (is_bool($value)) {
                    return $value;
                }
                $map = ['true' => true, 'false' => false, '1' => true, '0' => false];
                return (is_int($value) || is_string($value)) && array_key_exists((string)$value, $map)
                    ? $map[(string)$value]
                    : null;
            case 'array':
                if (!is_array($value) || !array_is_list($value)) {
                    return null;
                }
                $list = [];
                foreach ($value as $entry) {
                    $typed = is_array($entry) ? null : $this->typed($entry, $items);
                    if ($typed === null) {
                        return null;
                    }
                    $list[] = $typed;
                }
                return $list;
            default:
                return is_string($value) || is_int($value) || is_float($value) ? (string)$value : null;
        }
    }

    /**
     * A model may answer with 5.0 or "5" where the schema asks for an integer; anything that is not
     * a whole number PHP can hold exactly is refused rather than rounded.
     */
    public function integer(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return is_finite($value) && floor($value) === $value && abs($value) <= self::MAX_SAFE_INTEGER
                ? (int)$value
                : null;
        }

        return is_string($value) && preg_match('/^-?\d{1,18}\z/', $value) === 1 ? (int)$value : null;
    }

    /**
     * The enum in the type the model has to send, or no value of that type could match it.
     *
     * @param list<string> $enum
     * @return list<mixed>
     */
    public function enumOf(array $enum, string $type): array
    {
        $values = [];
        foreach ($enum as $entry) {
            $values[] = $this->typed($entry, $type) ?? $entry;
        }

        return $values;
    }

    /**
     * A typed value as a filter reads it: false is 0, not the empty string PHP makes of it.
     */
    public function asText(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return is_scalar($value) ? (string)$value : '';
    }
}
