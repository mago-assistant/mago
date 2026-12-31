<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Config;

use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * Settings for background jobs. Jobs are off until a merchant switches them on, and never run while
 * the assistant itself is off.
 */
class JobsConfig
{
    public const XML_PATH_ENABLED = 'mago/jobs/enabled';
    public const XML_PATH_MAX_ITEMS_WITHOUT_AI = 'mago/jobs/max_items_without_ai';
    public const XML_PATH_TIME_BUDGET = 'mago/jobs/time_budget_seconds';

    private const XML_PATH_ASSISTANT_ENABLED = 'mago/general/enabled';
    private const DEFAULT_MAX_ITEMS_WITHOUT_AI = 1000;
    private const DEFAULT_TIME_BUDGET = 20;

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ASSISTANT_ENABLED)
            && $this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED);
    }

    /**
     * The most products one job may change
     */
    public function maxItemsWithoutAi(): int
    {
        return ConfigNumber::positive($this->scopeConfig->getValue(self::XML_PATH_MAX_ITEMS_WITHOUT_AI), self::DEFAULT_MAX_ITEMS_WITHOUT_AI);
    }

    public function timeBudgetSeconds(): int
    {
        return ConfigNumber::positive($this->scopeConfig->getValue(self::XML_PATH_TIME_BUDGET), self::DEFAULT_TIME_BUDGET);
    }
}
