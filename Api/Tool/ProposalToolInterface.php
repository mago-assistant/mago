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
     * @param array<string, mixed> $input
     * @return array{question: string, confirm: string, decline: string}|null Null for the generic card
     */
    public function getProposal(array $input, int $adminUserId): ?array;
}
