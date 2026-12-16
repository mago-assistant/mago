<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Inline;

use MagoAssistant\Mago\Model\Conversation\ConversationSource;
use MagoAssistant\Mago\Model\Form\PageContext;

/**
 * What the Stream controller does with the "inline" part of a request: start the field assist turn
 * it asks for, or say why it cannot, and tag a conversation it opened as a field assist one.
 * A request without an "inline" part is an ordinary chat turn and passes through untouched.
 */
class InlineTurnStarter
{
    public const REQUEST_KEY = 'inline';

    public function __construct(
        private readonly InlineTurn $inlineTurn,
        private readonly InlineRequestNormalizer $inlineRequestNormalizer,
        private readonly InlineAssistConfig $inlineAssistConfig,
        private readonly ConversationSource $conversationSource
    ) {
    }

    /**
     * @param array<array-key, mixed> $postData
     * @return string|null Why the field assist turn cannot start, shown to the administrator
     */
    public function start(array $postData, ?PageContext $pageContext): ?string
    {
        if (!array_key_exists(self::REQUEST_KEY, $postData)) {
            return null;
        }

        if (!$this->inlineAssistConfig->isEnabled()) {
            return 'Field assist is turned off in Stores > Configuration > Mago Assistant > Field Assist.';
        }

        try {
            $this->inlineTurn->start($this->inlineRequestNormalizer->normalize($postData[self::REQUEST_KEY], $pageContext));
        } catch (InlineFieldUnavailableException $exception) {
            return $exception->getMessage();
        }

        return null;
    }

    public function isActive(): bool
    {
        return $this->inlineTurn->isActive();
    }

    public function tagNewConversation(int $conversationId): void
    {
        if ($this->inlineTurn->isActive()) {
            $this->conversationSource->markInline($conversationId);
        }
    }
}
