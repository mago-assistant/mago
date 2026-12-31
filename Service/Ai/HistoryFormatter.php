<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Ai;

use MagoAssistant\Mago\Api\Config\RepositoryInterface as ConfigRepository;
use MagoAssistant\Mago\Service\Media\ImageAttachmentValidator;

/**
 * Stored conversation rows as the messages sent to the model. A tool call goes along only when every
 * call of its message has a result.
 */
class HistoryFormatter
{
    public function __construct(
        private readonly ImageAttachmentValidator $imageAttachmentValidator,
        private readonly ConfigRepository $configRepository
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     * @param bool $withAttachments Send the stored images of user messages along, when uploads are enabled
     * @return array<int, array<string, mixed>>
     */
    public function format(array $messages, bool $withAttachments = false): array
    {
        $withAttachments = $withAttachments && $this->configRepository->isImageUploadsEnabled();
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
                if ($withAttachments && $role === 'user' && !empty($msg['attachments'])) {
                    $attachments = $this->imageAttachmentValidator->decodeStored($msg['attachments']);
                    if ($attachments !== []) {
                        $entry['attachments'] = $attachments;
                    }
                }
            }

            $formatted[] = $entry;
        }

        return $formatted;
    }
}
