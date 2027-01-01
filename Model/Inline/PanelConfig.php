<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Inline;

use Magento\Backend\Model\Auth\Session as AdminSession;
use Magento\Framework\AuthorizationInterface;
use MagoAssistant\Mago\Api\PanelConfigProviderInterface;
use MagoAssistant\Mago\Service\Inline\InlineAssistConfig;
use MagoAssistant\Mago\Service\Inline\InlineRequestNormalizer;
use MagoAssistant\Mago\Service\Inline\InlineToolSet;
use MagoAssistant\Mago\Service\Tool\ToolRegistry;

/**
 * What the field assist script needs from the server: whether it is on, whether this admin may
 * stage values (otherwise the popover answers questions only), and its translated sentences.
 */
class PanelConfig implements PanelConfigProviderInterface
{
    private const ACL_ASSISTANT = 'MagoAssistant_Mago::assistant_read';

    public function __construct(
        private readonly InlineAssistConfig $inlineAssistConfig,
        private readonly AuthorizationInterface $authorization,
        private readonly AdminSession $adminSession,
        private readonly ToolRegistry $toolRegistry,
        private readonly InlineToolSet $inlineToolSet
    ) {
    }

    public function getConfig(): array
    {
        if (!$this->isAvailable()) {
            return ['inlineAssist' => ['enabled' => false]];
        }

        return ['inlineAssist' => [
            'enabled' => true,
            'canPropose' => $this->inlineToolSet->canPropose($this->toolRegistry, $this->getAdminUserId()),
            'valueCap' => InlineRequestNormalizer::FULL_VALUE_CAP,
            'i18n' => $this->getTranslations(),
        ]];
    }

    private function isAvailable(): bool
    {
        return $this->inlineAssistConfig->isEnabled() && $this->authorization->isAllowed(self::ACL_ASSISTANT);
    }

    private function getAdminUserId(): ?int
    {
        $user = $this->adminSession->getUser();

        return $user && $user->getId() ? (int)$user->getId() : null;
    }

    /**
     * @return array<string, string>
     */
    private function getTranslations(): array
    {
        $sentences = [
            'Ask %1 about this field',
            'Ask about %1',
            'Ask %1 about %2',
            'Ask a question or ask for a value. Enter sends, Escape closes.',
            'Ask a question about this field. Enter sends, Escape closes.',
            'For example: add 15%',
            'For example: which option fits this product?',
            'For example: add the ones that match the name',
            'For example: fill it in from the rest of the form',
            'For example: make it shorter',
            'For example: rewrite this',
            'Refine it: shorter, more formal, …',
            'Refine it: shorter, another idea, …',
            'Refine it: round to .95, a bit lower, …',
            'Refine it: why this one? another option?',
            'Show changes',
            'Show new text',
            'Send',
            'Stop',
            'Stopped.',
            'Close',
            'Use this value',
            'Use these values',
            'Use anyway',
            'Shorten to %1 characters',
            'Make it at most %1 characters.',
            'Discard',
            'Discarded.',
            'Undo',
            'Conditions',
            'Apply to these items',
            'Replaces what is set in this section now. You can change every condition afterwards.',
            'The conditions are set.',
            'The items to apply the rule to are set.',
            'Could not set the conditions on this form.',
            'Undone.',
            'Undone. The field holds its earlier value again.',
            'Open in chat',
            'Try again',
            'Thinking…',
            'Preparing a proposal…',
            'Reading the form…',
            'Looking it up in the documentation…',
            'Looking up store data…',
            'You',
            'Now',
            'New',
            '(empty)',
            'Yes',
            'No',
            'Added',
            'Removed',
            '%1 characters',
            '%1 to %2 recommended',
            'at most %1',
            'Too long for this field.',
            'The field already holds this value.',
            'This store view stops using the default value for this field.',
            'Nothing is saved until you click Save on the page.',
            'In the field now. Not saved yet: click Save on the page to keep it.',
            'A proposal is ready to review.',
            'Changed by %1, not saved yet.',
            'Could not use it: the form on screen changed. Ask again.',
            'Could not set: %1.',
            'Something went wrong. Try again, or ask in the chat.',
            'This field holds more than %1 characters, too long for field assist. Ask in the chat instead.',
        ];

        return array_combine(
            $sentences,
            array_map(static fn (string $sentence): string => (string)__($sentence), $sentences)
        );
    }
}
