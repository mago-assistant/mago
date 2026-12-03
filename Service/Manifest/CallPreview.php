<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Manifest;

/**
 * The calls an action comes down to, without making any of them. Built from the same parameter
 * check and the same body as the calls themselves, so what the admin confirms is what is sent.
 *
 * @phpstan-import-type ActionDef from \MagoAssistant\Mago\Model\Manifest\Config\Converter
 * @phpstan-import-type ParamDef from \MagoAssistant\Mago\Model\Manifest\Config\Converter
 * @phpstan-import-type StepDef from \MagoAssistant\Mago\Model\Manifest\Config\Converter
 */
class CallPreview
{
    private const EXACT_IN_A_BROWSER = 9007199254740991;

    public function __construct(
        private readonly Placeholders $placeholders,
        private readonly ParamResolver $params,
        private readonly StepRequest $request
    ) {
    }

    /**
     * The calls the action comes down to, for the confirmation card: the route and the body as
     * they are sent, with the values the manifest fixes and its defaults, which the model never
     * names. A route segment only an earlier step can tell is left standing as its placeholder;
     * such a body field is listed under `from_steps`. What a read is filtered on is not repeated
     * here: the card lists what the model sent next to these calls.
     *
     * @param ActionDef $action
     * @param array<string, mixed> $input
     * @return list<array{
     *     method: string,
     *     path: string,
     *     body?: array<array-key, mixed>,
     *     from_steps?: array<string, string>,
     *     store?: string,
     *     when?: string
     * }>
     */
    public function of(array $action, array $input): array
    {
        [$values, $refusal] = $this->params->resolve($action, $input, true);
        if ($refusal !== null) {
            return [];
        }
        // On the stored card a personal value is still its token; shown as that, not left out
        foreach (array_keys($action['params']) as $name) {
            if ($this->params->holdsToken($input[$name] ?? null)) {
                $values[$name] = $input[$name];
            }
        }

        $storeCode = $this->request->storeCode($action, $values);
        $calls = [];
        foreach ($action['steps'] as $step) {
            $call = [
                'method' => $step['method'],
                'path' => '/V1/' . ltrim($this->placeholders->renderParams($step['path'], $values, true), '/'),
            ];
            if ($step['when'] !== null) {
                if ($this->placeholders->usesSteps($step['when'])) {
                    $call['when'] = $step['when'];
                } elseif (!$this->placeholders->isSet($step['when'], $values, [])) {
                    continue;
                }
            }
            if (in_array($step['method'], ['POST', 'PUT'], true)) {
                $body = $this->legible($this->request->body($action, $step, $values, [], true));
                $call['body'] = $step['body'] !== null && $step['body'] !== '' ? [$step['body'] => $body] : $body;
                $fromSteps = $this->fromSteps($step, $values);
                if ($fromSteps !== []) {
                    $call['from_steps'] = $fromSteps;
                }
            }
            if ($storeCode !== null) {
                $call['store'] = $storeCode;
            }
            $calls[] = $call;
        }

        return $calls;
    }

    /**
     * The body fields only an earlier step can fill in, by name, with the expression they are made
     * of. Kept apart from the body: a text the model sends that merely looks like a placeholder is
     * a value in the body, and must not read as "taken from the record".
     *
     * @param StepDef $step
     * @param array<string, mixed> $values
     * @return array<string, string>
     */
    private function fromSteps(array $step, array $values): array
    {
        $fields = [];
        foreach ($step['fields'] as $field) {
            if ($this->placeholders->usesSteps($field['value'])) {
                $fields[$field['name']] = $this->placeholders->renderParams($field['value'], $values);
            }
        }

        return $fields;
    }

    /**
     * A whole number too large for a browser to show exactly is shown as the digits it is.
     *
     * @param array<array-key, mixed> $body
     * @return array<array-key, mixed>
     */
    private function legible(array $body): array
    {
        foreach ($body as $key => $value) {
            if (is_array($value)) {
                $body[$key] = $this->legible($value);
            } elseif (is_int($value) && abs($value) > self::EXACT_IN_A_BROWSER) {
                $body[$key] = (string)$value;
            }
        }

        return $body;
    }
}
