<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Manifest;

/**
 * What a step sends: the body of a writing call and the store view it runs in, from the values the
 * action was called with and the answers of the steps before it. The tool and the preview for the
 * confirmation card both build the body here, so the card cannot show another one than is sent.
 *
 * @phpstan-import-type ActionDef from \MagoAssistant\Mago\Model\Manifest\Config\Converter
 * @phpstan-import-type ParamDef from \MagoAssistant\Mago\Model\Manifest\Config\Converter
 * @phpstan-import-type StepDef from \MagoAssistant\Mago\Model\Manifest\Config\Converter
 */
class StepRequest
{
    public function __construct(
        private readonly Placeholders $placeholders,
        private readonly ParamResolver $params
    ) {
    }

    /**
     * Body of a writing step: the declared fields when the step lists them, else every body
     * parameter the call carries (path parameters included, as Magento expects the id in the entity).
     *
     * @param ActionDef $action
     * @param StepDef $step
     * @param array<string, mixed> $values
     * @param array<string, array<array-key, mixed>> $steps
     * @param bool $preview Before any step ran: a field read from a step is left to fromSteps()
     * @return array<string, mixed>
     */
    public function body(array $action, array $step, array $values, array $steps, bool $preview = false): array
    {
        if ($step['fields'] !== []) {
            $body = [];
            foreach ($step['fields'] as $field) {
                if ($preview && $this->placeholders->usesSteps($field['value'])) {
                    continue;
                }
                $value = $this->placeholders->value($field['value'], $values, $steps)
                    ?? $this->placeholders->render($field['value'], $values, $steps);
                if ($value === '') {
                    continue;
                }
                if ($preview && $this->params->holdsToken($value)) {
                    // Still a token on the stored card; a cast would drop it as not a number
                    $body[$field['name']] = $value;
                    continue;
                }
                $cast = $this->cast($value, $field['as']);
                if ($cast !== null) {
                    $body[$field['name']] = $cast;
                }
            }

            return $body;
        }

        $body = [];
        foreach ($action['params'] as $name => $param) {
            if (!in_array($param['in'], ['body', 'path'], true) || !array_key_exists($name, $values)) {
                continue;
            }
            $body[$name] = $values[$name];
        }

        return $body;
    }

    /**
     * The value as the step field asks for it, or null when it cannot be read that way: a field
     * that would otherwise be sent as a made-up 0 or an empty text is left out of the body.
     */
    private function cast(mixed $value, string $as): mixed
    {
        return match ($as) {
            // As strict as an integer parameter: 5.7 is not 5, and a text is not 0
            'int' => is_bool($value) ? (int)$value : $this->params->integer($value),
            'string' => is_scalar($value) ? $this->params->asText($value) : null,
            'list' => is_array($value) ? array_values($value) : [$value],
            default => $value,
        };
    }

    /**
     * @param ActionDef $action
     * @param array<string, mixed> $values
     */
    public function storeCode(array $action, array $values): ?string
    {
        foreach ($action['params'] as $name => $param) {
            $value = $values[$name] ?? null;
            if ($param['in'] === 'store' && (is_string($value) || is_int($value)) && $value !== '') {
                return (string)$value;
            }
        }

        return null;
    }
}
