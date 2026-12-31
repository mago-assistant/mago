<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Config;

use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * Settings for automations. They are off until a merchant switches them on, never run while the
 * assistant is off, and an automation that changes products also needs background jobs.
 */
class AutomationsConfig
{
    public const XML_PATH_ENABLED = 'mago/automations/enabled';
    public const XML_PATH_MAX_CHANGES_PER_RUN = 'mago/automations/max_changes_per_run';
    public const XML_PATH_EMAIL_IDENTITY = 'mago/automations/email_identity';
    public const XML_PATH_KEEP_RUNS_DAYS = 'mago/automations/keep_runs_days';

    private const XML_PATH_ASSISTANT_ENABLED = 'mago/general/enabled';
    private const DEFAULT_MAX_CHANGES_PER_RUN = 50;
    private const DEFAULT_EMAIL_IDENTITY = 'general';
    private const DEFAULT_KEEP_RUNS_DAYS = 90;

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
     * An unattended run that would change more products than this changes nothing and asks an admin
     */
    public function maxChangesPerRun(): int
    {
        return ConfigNumber::positive($this->scopeConfig->getValue(self::XML_PATH_MAX_CHANGES_PER_RUN), self::DEFAULT_MAX_CHANGES_PER_RUN);
    }

    /**
     * The run history is removed this long after a run; 0 keeps it
     */
    public function keepRunsDays(): int
    {
        return ConfigNumber::zeroMeansOff($this->scopeConfig->getValue(self::XML_PATH_KEEP_RUNS_DAYS), self::DEFAULT_KEEP_RUNS_DAYS);
    }

    public function emailIdentity(): string
    {
        $identity = (string)$this->scopeConfig->getValue(self::XML_PATH_EMAIL_IDENTITY);

        return $identity === '' ? self::DEFAULT_EMAIL_IDENTITY : $identity;
    }
}
