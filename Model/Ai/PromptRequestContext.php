<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Ai;

use MagoAssistant\Mago\Api\Ai\PromptRequestContextInterface;

/**
 * The request context of the current request. The chat controller sets it once, from the client's
 * payload; prompt contributors read their own namespace through PromptRequestContextInterface.
 * Magento shares one instance across a request, the same way PageContextHolder relies on.
 *
 * The payload is client input, so it is reduced to a bounded shape before anyone reads it: keys of a
 * plain name, nested arrays at most MAX_DEPTH deep with at most MAX_ITEMS entries each, strings cut to
 * MAX_STRING characters, scalars and null only, and the whole thing dropped when it is still bigger than
 * MAX_BYTES once encoded. Anything outside those limits is left out, never an error: a bad context must
 * not stop a message from being answered.
 */
class PromptRequestContext implements PromptRequestContextInterface
{
    public const MAX_NAMESPACES = 20;
    public const MAX_ITEMS = 50;
    public const MAX_DEPTH = 3;
    public const MAX_STRING = 1000;
    public const MAX_BYTES = 16384;

    private const KEY_PATTERN = '/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/';

    /** @var array<string, array<string, mixed>> */
    private array $namespaces = [];

    /**
     * @param mixed $raw the decoded "context" field of the request
     */
    public function set(mixed $raw): void
    {
        $this->namespaces = [];
        if (!is_array($raw) || array_is_list($raw)) {
            return;
        }

        $clean = [];
        foreach ($raw as $namespace => $value) {
            if (count($clean) >= self::MAX_NAMESPACES) {
                break;
            }
            if (!is_string($namespace) || !preg_match(self::KEY_PATTERN, $namespace)) {
                continue;
            }
            // A namespace holds an object. A list or a scalar under it is not something a module sent
            if (!is_array($value) || ($value !== [] && array_is_list($value))) {
                continue;
            }
            $clean[$namespace] = $this->clean($value, 1);
        }

        $encoded = json_encode($clean);
        if ($encoded === false || strlen($encoded) > self::MAX_BYTES) {
            return;
        }
        $this->namespaces = $clean;
    }

    public function get(string $namespace): array
    {
        return $this->namespaces[$namespace] ?? [];
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private function clean(array $value, int $depth): array
    {
        $isList = array_is_list($value);
        $out = [];
        foreach ($value as $key => $item) {
            if (count($out) >= self::MAX_ITEMS) {
                break;
            }
            if (!$isList && (!is_string($key) || !preg_match(self::KEY_PATTERN, $key))) {
                continue;
            }
            if (is_string($item)) {
                $item = mb_substr($item, 0, self::MAX_STRING);
            } elseif (is_array($item)) {
                if ($depth >= self::MAX_DEPTH) {
                    continue;
                }
                $item = $this->clean($item, $depth + 1);
            } elseif (!is_int($item) && !is_float($item) && !is_bool($item) && $item !== null) {
                continue;
            }
            if ($isList) {
                $out[] = $item;
            } else {
                $out[$key] = $item;
            }
        }

        return $out;
    }
}
