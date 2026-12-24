<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Tool;

/**
 * A tool whose write can word its own confirmation card; see Api\Skill\ProposalActionInterface
 *
 * @api
 */
interface ProposalToolInterface extends ToolInterface
{
    /**
     * The question and button labels for the card, or null for the generic card
     *
     * @param array<string, mixed> $input
     * @return array{question: string, confirm: string, decline: string, binding?: array<string, int|string>}|null
     */
    public function getProposal(array $input, int $adminUserId): ?array;
}
