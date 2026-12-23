<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Conversation;

use RuntimeException;

/**
 * No selected action ran. A replacement, when there is one, needs its own claim and approval.
 */
final class ConfirmationChanged extends RuntimeException
{
    /**
     * @param array<int, array<string, mixed>> $tools Display copy for the live card
     * @param array<int, array<string, mixed>> $toolCalls Tokenised copy to persist
     * @param array<string, string> $tokens Values behind the tokens in the message, for the live panel
     */
    public function __construct(
        string $message,
        public readonly array $tools = [],
        public readonly array $toolCalls = [],
        public readonly array $tokens = []
    ) {
        parent::__construct($message);
    }
}
