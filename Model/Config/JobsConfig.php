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
    public const XML_PATH_MAX_ITEMS = 'mago/jobs/max_items_per_job';
    public const XML_PATH_MAX_ITEMS_WITHOUT_AI = 'mago/jobs/max_items_without_ai';
    public const XML_PATH_TIME_BUDGET = 'mago/jobs/time_budget_seconds';
    public const XML_PATH_AI_TOKEN_BUDGET = 'mago/jobs/ai_token_budget';
    public const XML_PATH_REMIND_AFTER_HOURS = 'mago/jobs/remind_after_hours';
    public const XML_PATH_PROPOSAL_EXPIRY_DAYS = 'mago/jobs/proposal_expiry_days';
    public const XML_PATH_KEEP_JOBS_DAYS = 'mago/jobs/keep_jobs_days';
    public const XML_PATH_KEEP_CHANGE_LOG_DAYS = 'mago/jobs/keep_change_log_days';

    private const XML_PATH_ASSISTANT_ENABLED = 'mago/general/enabled';
    private const DEFAULT_MAX_ITEMS = 100;
    private const DEFAULT_MAX_ITEMS_WITHOUT_AI = 1000;
    private const DEFAULT_TIME_BUDGET = 20;
    private const DEFAULT_AI_TOKEN_BUDGET = 300000;
    private const DEFAULT_REMIND_AFTER_HOURS = 24;
    private const DEFAULT_PROPOSAL_EXPIRY_DAYS = 14;
    private const DEFAULT_KEEP_JOBS_DAYS = 90;
    private const DEFAULT_KEEP_CHANGE_LOG_DAYS = 365;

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
     * For a job that has the AI write a text per product: every item costs an AI call
     */
    public function maxItemsWithAi(): int
    {
        return ConfigNumber::positive($this->scopeConfig->getValue(self::XML_PATH_MAX_ITEMS), self::DEFAULT_MAX_ITEMS);
    }

    /**
     * For a job that only saves values: cheap per item, so it may cover many more
     */
    public function maxItemsWithoutAi(): int
    {
        return ConfigNumber::positive($this->scopeConfig->getValue(self::XML_PATH_MAX_ITEMS_WITHOUT_AI), self::DEFAULT_MAX_ITEMS_WITHOUT_AI);
    }

    public function timeBudgetSeconds(): int
    {
        return ConfigNumber::positive($this->scopeConfig->getValue(self::XML_PATH_TIME_BUDGET), self::DEFAULT_TIME_BUDGET);
    }

    public function aiTokenBudget(): int
    {
        return ConfigNumber::positive($this->scopeConfig->getValue(self::XML_PATH_AI_TOKEN_BUDGET), self::DEFAULT_AI_TOKEN_BUDGET);
    }

    /**
     * Remind the admin once when changes waited this long for them; 0 never reminds
     */
    public function remindAfterHours(): int
    {
        return ConfigNumber::zeroMeansOff($this->scopeConfig->getValue(self::XML_PATH_REMIND_AFTER_HOURS), self::DEFAULT_REMIND_AFTER_HOURS);
    }

    /**
     * Proposals nobody decided on for this long are rejected; 0 keeps them waiting
     */
    public function proposalExpiryDays(): int
    {
        return ConfigNumber::zeroMeansOff($this->scopeConfig->getValue(self::XML_PATH_PROPOSAL_EXPIRY_DAYS), self::DEFAULT_PROPOSAL_EXPIRY_DAYS);
    }

    /**
     * Finished jobs are removed this long after they finished; 0 keeps them
     */
    public function keepJobsDays(): int
    {
        return ConfigNumber::zeroMeansOff($this->scopeConfig->getValue(self::XML_PATH_KEEP_JOBS_DAYS), self::DEFAULT_KEEP_JOBS_DAYS);
    }

    /**
     * Change Log entries are removed this long after the change; 0 keeps them
     */
    public function keepChangeLogDays(): int
    {
        return ConfigNumber::zeroMeansOff($this->scopeConfig->getValue(self::XML_PATH_KEEP_CHANGE_LOG_DAYS), self::DEFAULT_KEEP_CHANGE_LOG_DAYS);
    }
}
