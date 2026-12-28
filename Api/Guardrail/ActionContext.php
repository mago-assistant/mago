<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Guardrail;

/**
 * A write as the server will run it, built by Mago and never by the model
 *
 * @api
 */
final readonly class ActionContext
{
    /** Before the confirmation card is shown */
    public const PHASE_PROPOSAL = 'proposal';

    /** After the admin confirmed, just before the first selected call runs */
    public const PHASE_CONFIRMATION = 'confirmation';

    /**
     * @param int $adminUserId The admin who proposes or confirms the write, from the session or token
     * @param string $toolName As the tool's getName() returns it, for example coupon_manager
     * @param string $action The action, or '' for a tool without actions
     * @param array<string, mixed> $arguments The arguments the action takes, with real values instead of
     *     privacy tokens. An update holds only what changes: look up the current record for the rest.
     * @param string $phase One of the PHASE_ constants
     */
    public function __construct(
        public int $adminUserId,
        public string $toolName,
        public string $action,
        public array $arguments,
        public string $phase
    ) {
    }
}
