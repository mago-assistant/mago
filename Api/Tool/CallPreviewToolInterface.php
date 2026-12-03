<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Tool;

/**
 * A tool that can say which calls a proposed write comes down to, so the confirmation card shows
 * what is about to be sent and not only what the model asked for. Kept apart from ToolInterface so
 * existing tools outside this module need not implement it.
 * @api
 */
interface CallPreviewToolInterface
{
    /**
     * The calls the input leads to, in the order they run, without making any of them.
     *
     * `body` is what a writing call sends, with every fixed value and default the tool adds itself.
     * `from_steps` names the body fields that an earlier call fills in, with the expression each is
     * made of; they are not in `body`. `store` is the store view the call runs in. `when` is set on
     * a call that only runs depending on the answer of an earlier one. The card lists these calls
     * below what the model sent, so an empty list leaves the card as it is.
     *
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
    public function getCallPreview(array $input): array;
}
