<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Skill;

/**
 * An action whose call depends on what the conversation already settled, such as a form that was
 * put to the user before. Kept apart from ActionInterface so existing actions need not implement it.
 * @api
 */
interface HistoryAwareActionInterface
{
    /** Key of a result that put a form to the user instead of running the call; the call is stored with it */
    public const ASK_FIELDS = 'ask_fields';

    /** Key of a result that says the call did not run */
    public const NOT_CREATED = 'not_created';

    /**
     * @param array<string, mixed> $params The call's input
     * @param array<int, array<string, mixed>> $history The conversation as sent to the model
     * @param int $turnStart Index in $history of the message the current turn answers
     * @return array<string, mixed> The input to propose and run
     */
    public function withHistory(array $params, array $history, int $turnStart): array;
}
