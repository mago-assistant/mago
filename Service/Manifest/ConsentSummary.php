<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Manifest;

use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;

/**
 * What an admin agrees to by switching a manifest tool on, read from the manifest itself: each
 * action with what it does to the store, and the fields of its answer whose values reach the AI
 * provider as readable text. The values of other fields are replaced by a token or left out.
 *
 * It is not all the provider reads of the tool: its name, descriptions and instructions go there
 * as the module wrote them, and so does the message of a route that fails. The skill page says so
 * next to this list.
 *
 * @phpstan-import-type ActionDef from \MagoAssistant\Mago\Model\Manifest\Config\Converter
 * @phpstan-type ActionSummary array{
 *     name: string, description: string, kind: string, readable: list<string>, all_readable: bool
 * }
 */
class ConsentSummary
{
    public const READS = 'read';
    public const WRITES = 'write';
    public const CANNOT_BE_UNDONE = 'irreversible';

    /**
     * @return list<ActionSummary>
     */
    public function of(ManifestTool $tool): array
    {
        $summary = [];
        foreach ($tool->getDefinition()['actions'] as $action) {
            $summary[] = [
                'name' => $action['name'],
                'description' => $action['description'],
                'kind' => $this->kind($action),
                'readable' => $this->readable($action),
                'all_readable' => ($action['fields'][PiiClass::ANY][0] ?? null) === PiiClass::PUBLIC,
            ];
        }

        return $summary;
    }

    /**
     * @param ActionDef $action
     */
    private function kind(array $action): string
    {
        if ($action['readonly']) {
            return self::READS;
        }

        return $action['irreversible'] ? self::CANNOT_BE_UNDONE : self::WRITES;
    }

    /**
     * The fields the manifest names as public, without the ones the privacy filter turns into a
     * token whatever the manifest says.
     *
     * @param ActionDef $action
     * @return list<string>
     */
    private function readable(array $action): array
    {
        $fields = [];
        foreach ($action['fields'] as $field => $rule) {
            $field = (string)$field;
            if ($field !== PiiClass::ANY
                && $rule[0] === PiiClass::PUBLIC
                && !isset(PrivacyFilter::NEVER_PUBLIC[$field])
                && !$this->isOverruled($action, $field)
            ) {
                $fields[] = $field;
            }
        }
        sort($fields);

        return $fields;
    }

    /**
     * A rule the tool does not follow: the url of a link always crosses as a token, and a route's
     * own `_links` are taken out of its answer.
     *
     * @param ActionDef $action
     */
    private function isOverruled(array $action, string $field): bool
    {
        return $field === '_links' || ($field === 'url' && $action['links'] !== []);
    }
}
