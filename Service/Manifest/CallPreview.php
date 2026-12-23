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

    /**
     * A token exactly as the vault writes one. Only that is left readable in a previewed route:
     * anything else that merely looks like a token is a value, and is encoded as the call sends it.
     */
    private const VAULT_TOKEN = '/^(?:mago:\/\/[a-z]+_\d+|\[[a-z]+_\d+\])$/';

    public function __construct(
        private readonly Placeholders $placeholders,
        private readonly ParamResolver $params,
        private readonly StepRequest $request
    ) {
    }

    /**
     * The calls the action comes down to, for the confirmation card: the route and the body as
     * they are sent, with the values the manifest fixes and its defaults, which the model never
     * names. A writing step takes its route and body from the parameters of the action only (a
     * manifest that feeds one from an earlier step is not loaded), so every write is shown whole.
     * The route of a read that an earlier step fills in is left standing as its placeholder. What
     * a read is filtered on is not repeated here: the card lists what the model sent next to these
     * calls.
     *
     * @param ActionDef $action
     * @param array<string, mixed> $input
     * @return list<array{
     *     method: string,
     *     path: string,
     *     body?: array<array-key, mixed>,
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
        $readable = [];
        foreach (array_keys($action['params']) as $name) {
            if ($this->params->holdsToken($input[$name] ?? null)) {
                $values[$name] = $input[$name];
                if (is_string($input[$name]) && preg_match(self::VAULT_TOKEN, $input[$name]) === 1) {
                    // In a route too: encoded, the panel could no longer put the value back
                    $readable[rawurlencode($input[$name])] = $input[$name];
                }
            }
        }

        $storeCode = $this->request->storeCode($action, $values);
        $calls = [];
        foreach ($action['steps'] as $step) {
            $call = [
                'method' => $step['method'],
                'path' => '/V1/' . ltrim(
                    strtr($this->placeholders->renderParams($step['path'], $values, true), $readable),
                    '/'
                ),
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
            }
            if ($storeCode !== null) {
                $call['store'] = $storeCode;
            }
            $calls[] = $call;
        }

        return $calls;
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
