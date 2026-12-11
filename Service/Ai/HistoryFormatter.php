<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Ai;

/**
 * Stored conversation rows as the messages sent to the model. A tool call goes along only when every
 * call of its message has a result.
 */
class HistoryFormatter
{
    /**
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, array<string, mixed>>
     */
    public function format(array $messages): array
    {
        $toolResponseIds = [];
        foreach ($messages as $msg) {
            $id = (string)($msg['tool_call_id'] ?? '');
            if (($msg['role'] ?? '') === 'tool' && $id !== '') {
                $toolResponseIds[$id] = true;
            }
        }

        $formatted = [];
        foreach ($messages as $msg) {
            $role = $msg['role'] ?? 'user';
            $content = $msg['content'] ?? '';
            $toolCallId = (string)($msg['tool_call_id'] ?? '');

            if (!empty($msg['tool_calls'])) {
                $tc = $msg['tool_calls'];
                if (is_string($tc)) {
                    try {
                        $tc = json_decode($tc, true, 512, JSON_THROW_ON_ERROR);
                    } catch (\Throwable $e) {
                        $tc = [];
                    }
                }
                $allResolved = true;
                foreach ($tc as $call) {
                    if (!isset($toolResponseIds[(string)($call['id'] ?? '')])) {
                        $allResolved = false;
                        break;
                    }
                }
                if ($allResolved && !empty($tc)) {
                    $entry = ['role' => $role, 'content' => $content, 'tool_calls' => $tc];
                } else {
                    if (empty(trim($content))) {
                        continue;
                    }
                    $entry = ['role' => $role, 'content' => $content];
                }
            } elseif ($role === 'tool') {
                $entry = ['role' => $role, 'content' => $content];
                if ($toolCallId !== '') {
                    $entry['tool_call_id'] = $toolCallId;
                }
            } else {
                $entry = ['role' => $role, 'content' => $content];
                if ($toolCallId !== '') {
                    $entry['tool_call_id'] = $toolCallId;
                }
            }

            $formatted[] = $entry;
        }

        return $formatted;
    }
}
