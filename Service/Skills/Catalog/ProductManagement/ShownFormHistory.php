<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement;

use MagoAssistant\Mago\Api\Skill\HistoryAwareActionInterface;

/**
 * A form put to the user is a refusal answered before any confirmation card, so no tool row is stored
 * for it and the next request would drop the call from the history. The call is stored with its
 * ask_fields; this puts the tool result back so the history reads as it did when the form was shown.
 * The assistant message then lists only calls that have a result, so no tool row is left without its call.
 */
class ShownFormHistory
{
    /**
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, array<string, mixed>>
     */
    public function restore(array $messages): array
    {
        $answered = [];
        foreach ($messages as $message) {
            $id = (string)($message['tool_call_id'] ?? '');
            if (($message['role'] ?? '') === 'tool' && $id !== '') {
                $answered[$id] = true;
            }
        }

        $restored = [];
        foreach ($messages as $message) {
            if (($message['role'] ?? '') !== 'assistant') {
                $restored[] = $message;
                continue;
            }
            $toolCalls = $message['tool_calls'] ?? [];
            if (is_string($toolCalls)) {
                $toolCalls = json_decode($toolCalls, true);
            }
            $toolCalls = is_array($toolCalls) ? $toolCalls : [];

            $results = [];
            $kept = [];
            foreach ($toolCalls as $toolCall) {
                $id = (string)($toolCall['id'] ?? '');
                if ($id === '') {
                    continue;
                }
                if (isset($answered[$id])) {
                    $kept[] = $toolCall;
                } elseif (!empty($toolCall[HistoryAwareActionInterface::ASK_FIELDS])) {
                    $kept[] = $toolCall;
                    $results[] = [
                        'role' => 'tool',
                        'tool_call_id' => $id,
                        'content' => json_encode(
                            [
                                CreateProductAction::NOT_CREATED => true,
                                HistoryAwareActionInterface::ASK_FIELDS => $toolCall[HistoryAwareActionInterface::ASK_FIELDS],
                            ],
                            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                        ),
                    ];
                }
            }

            if ($results !== []) {
                $message['tool_calls'] = $kept;
            }
            $restored[] = $message;
            array_push($restored, ...$results);
        }

        return $restored;
    }
}
