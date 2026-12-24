<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Skill;

/**
 * A write that asks its own question on the confirmation card, with its own button labels, instead of the
 * tool description and a plain Allow: "Change your low-stock threshold from 5 to 20 units?" with
 * "Save for me" and "Just this time". The card is still bound to the stored proposal like any other.
 *
 * @api
 */
interface ProposalActionInterface extends ActionInterface
{
    /**
     * Read the current state where it helps; never change anything here.
     *
     * @param array<string, mixed> $params Tool call parameters, as the action will receive them
     * @return array{question: string, confirm: string, decline: string}
     */
    public function getProposal(array $params, int $adminUserId): array;
}
