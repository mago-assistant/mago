<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use MagoAssistant\Mago\Model\Conversation\ConversationSource;

/**
 * Where a conversation started, for the Conversations grid's column and filter
 */
class ConversationSourceOptions implements OptionSourceInterface
{
    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => ConversationSource::CHAT, 'label' => (string)__('Chat')],
            ['value' => ConversationSource::INLINE, 'label' => (string)__('Field assist')],
        ];
    }
}
