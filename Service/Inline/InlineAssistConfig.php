<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Inline;

use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * Settings of field assist (Stores > Configuration > Mago Assistant > Field Assist). Kept apart from
 * the @api config RepositoryInterface so adding the feature does not break its implementations.
 */
class InlineAssistConfig
{
    public const XML_PATH_ENABLED = 'mago/inline/enabled';
    public const XML_PATH_AI_SERVICE = 'mago/inline/ai_service';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED);
    }

    /**
     * The AI service a field assist turn runs on, or an empty string for the one the chat uses
     */
    public function getAiServiceId(): string
    {
        return trim((string)$this->scopeConfig->getValue(self::XML_PATH_AI_SERVICE));
    }
}
