<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Notification;

use Magento\Framework\Escaper;
use MagoAssistant\Mago\Api\ConversationRepositoryInterface;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;

/**
 * An answer of an automation as HTML for one reader: in the email and on the automation page alike,
 * customer data shows only to a reader who may see customers, and is hidden for everyone else
 */
class AnswerHtml
{
    public const HIDDEN = '[hidden]';
    private const ROLE_ASSISTANT = 'assistant';

    public function __construct(
        private readonly MarkdownEmail $markdownEmail,
        private readonly PrivacyService $privacyService,
        private readonly Escaper $escaper,
        private readonly ConversationRepositoryInterface $conversationRepository
    ) {
    }

    /**
     * Call PrivacyService::beginConversation() for the answer's conversation first, so its values
     * can be put back
     */
    public function forReader(string $markdown, bool $maySeeCustomerData): string
    {
        $html = $this->markdownEmail->toHtml($markdown);
        if (!$maySeeCustomerData) {
            return $this->privacyService->hideTokens($html, self::HIDDEN);
        }

        $values = $this->privacyService->tokenValues($html);

        return $this->privacyService->hideTokens(
            strtr($html, array_map(fn (string $value): string => $this->escaper->escapeHtml($value), $values)),
            self::HIDDEN
        );
    }

    /**
     * The last answer of the conversation a run had, or null when it has none
     */
    public function ofConversation(int $conversationId, bool $maySeeCustomerData): ?string
    {
        $answers = array_filter(
            $this->conversationRepository->getMessages($conversationId),
            static fn (array $message): bool => ($message['role'] ?? '') === self::ROLE_ASSISTANT
                && trim((string)($message['content'] ?? '')) !== ''
        );
        if ($answers === []) {
            return null;
        }
        $this->privacyService->beginConversation($conversationId);

        return $this->forReader((string)end($answers)['content'], $maySeeCustomerData);
    }
}
