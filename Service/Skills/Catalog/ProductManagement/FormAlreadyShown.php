<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement;

use MagoAssistant\Mago\Api\Skill\HistoryAwareActionInterface;

class FormAlreadyShown
{
    /**
     * Whether an earlier turn already put the product form to the user for this sku and the product
     * was not created since. The form also counts as answered for a product of the same name when the
     * call made after it was refused because its sku exists: the user then picks another sku for that
     * product. Any product created since ends that.
     * Messages from $turnStart on are left out: a form shown in the turn being answered has not been
     * answered yet.
     *
     * @param array<int, array<string, mixed>> $messages
     */
    public function forSku(array $messages, string $sku, int $turnStart, string $name = ''): bool
    {
        $sku = strtolower(trim($sku));
        if ($sku === '') {
            return false;
        }

        $name = strtolower(trim($name));
        $calls = [];
        $shown = false;
        $carried = false;
        foreach (array_slice($messages, 0, max($turnStart, 0), true) as $message) {
            foreach ((array)($message['tool_calls'] ?? []) as $toolCall) {
                $input = (array)($toolCall['input'] ?? []);
                $id = (string)($toolCall['id'] ?? '');
                if ($id !== '' && ($input['action'] ?? '') === CreateProductAction::NAME) {
                    $calls[$id] = [
                        'sameSku' => strtolower(trim((string)($input['sku'] ?? ''))) === $sku,
                        'answered' => !empty($input['details_asked']),
                        'name' => strtolower(trim((string)($input['name'] ?? ''))),
                    ];
                }
            }
            $id = (string)($message['tool_call_id'] ?? '');
            if (($message['role'] ?? '') !== 'tool' || $id === '' || !isset($calls[$id])) {
                continue;
            }
            $result = json_decode((string)($message['content'] ?? ''), true);
            if (!is_array($result)) {
                continue;
            }
            $call = $calls[$id];
            if (!empty($result[HistoryAwareActionInterface::ASK_FIELDS])) {
                $shown = $shown || $call['sameSku'];
            } elseif (!empty($result['sku_exists']) && $call['answered']) {
                $carried = $name !== '' && $call['name'] === $name;
            } elseif (!isset($result['error'])
                && empty($result[HistoryAwareActionInterface::NOT_CREATED])
                && empty($result['skipped'])
            ) {
                $carried = false;
                $shown = $shown && !$call['sameSku'];
            }
        }

        return $shown || $carried;
    }
}
