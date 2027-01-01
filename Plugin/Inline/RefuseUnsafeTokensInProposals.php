<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Plugin\Inline;

use MagoAssistant\Mago\Api\Tool\ToolInterface;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;
use MagoAssistant\Mago\Service\Skills\Form\FieldAssist;
use MagoAssistant\Mago\Service\Tool\ToolCallGate;

/**
 * A field assist proposal goes into a form field with one click, so it gets the two refusals every
 * write gets: no admin URL token (it rehydrates into a URL carrying the admin secret key) and no
 * customer-written token (a review, its title, a nickname is never copied into store data).
 * ChatService only checks those for write actions, and propose_values is read-only because it
 * stages nothing itself. The gate sees the call's raw, still tokenised arguments, before they are
 * rehydrated, which is where a resolvable token can still be recognised.
 */
class RefuseUnsafeTokensInProposals
{
    public function __construct(
        private readonly PrivacyService $privacyService
    ) {
    }

    /**
     * @param array<string, mixed> $input
     */
    public function afterDenialReason(
        ToolCallGate $subject,
        ?string $result,
        ToolInterface $tool,
        array $input,
        ?int $adminUserId = null
    ): ?string {
        if ($result !== null || $tool->getName() !== FieldAssist::NAME) {
            return $result;
        }

        if ($this->privacyService->containsSensitiveToken($input)) {
            return 'This proposal would put an admin URL into a field. Ask the administrator to enter it '
                . 'directly on the form.';
        }

        if ($this->privacyService->containsCustomerWrittenToken($input)) {
            return 'This proposal would copy text a customer wrote (a review, its title or the reviewer\'s '
                . 'nickname) into store data, which is never done. Write the value in your own words instead.';
        }

        return null;
    }
}
