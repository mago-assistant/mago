<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Handler;

use MagoAssistant\Mago\Api\Automation\AutomationException;

/**
 * One thing to keep an eye on inside Magento: a cron job that must keep succeeding, or a kind of
 * record that must keep coming in (orders, reviews, customers)
 */
final class HealthCheck
{
    public const CRON_JOB = 'cron_job';
    public const NEW_RECORDS = 'new_records';

    public const RECORDS = [
        'orders' => ['table' => 'sales_order', 'id' => 'entity_id', 'acl' => 'Magento_Sales::sales'],
        'reviews' => ['table' => 'review', 'id' => 'review_id', 'acl' => 'Magento_Review::reviews_all'],
        'customers' => ['table' => 'customer_entity', 'id' => 'entity_id', 'acl' => 'Magento_Customer::manage'],
    ];

    public const ACL_CRON = 'Magento_Config::dev';

    /** Cron jobs a merchant knows by what they do */

    private const MAX_HOURS = 24 * 90;

    private function __construct(
        public readonly string $type,
        public readonly string $subject,
        public readonly int $maxHours
    ) {
    }

    /**
     * @param array<string, mixed> $check type, job_code or records, max_hours
     * @throws AutomationException
     */
    public static function fromArray(array $check): self
    {
        $type = (string)($check['type'] ?? '');
        $maxHours = (int)($check['max_hours'] ?? 0);
        $subject = trim((string)($type === self::CRON_JOB ? ($check['job_code'] ?? '') : ($check['records'] ?? '')));

        if (!in_array($type, [self::CRON_JOB, self::NEW_RECORDS], true)) {
            throw AutomationException::because('A check is either "cron_job" or "new_records".');
        }
        if ($subject === '' || ($type === self::NEW_RECORDS && !isset(self::RECORDS[$subject]))) {
            throw AutomationException::because($type === self::CRON_JOB
                ? 'A cron_job check needs the job_code, e.g. from cron_status.'
                : 'A new_records check needs records: ' . implode(', ', array_keys(self::RECORDS)) . '.');
        }
        if ($maxHours < 1 || $maxHours > self::MAX_HOURS) {
            throw AutomationException::because(sprintf('max_hours must be between 1 and %d.', self::MAX_HOURS));
        }

        return new self($type, $subject, $maxHours);
    }

    public function key(): string
    {
        return $this->type . ':' . $this->subject;
    }

    public function acl(): string
    {
        return $this->type === self::CRON_JOB ? self::ACL_CRON : self::RECORDS[$this->subject]['acl'];
    }

    /**
     * What is checked, as the merchant knows it: "Mago's background job runner (cron job mago_run_jobs)"
     */
    public function name(): string
    {
        if ($this->type !== self::CRON_JOB) {
            return $this->recordsName();
        }

        $known = $this->knownJobName();

        return $known === null
            ? (string)__('the cron job %1', $this->subject)
            : (string)__('%1 (cron job %2)', $known, $this->subject);
    }

    /**
     * Cron jobs a merchant knows by what they do
     */
    private function knownJobName(): ?string
    {
        return match ($this->subject) {
            'mago_run_jobs' => (string)__("Mago's background job runner"),
            'mago_run_automations' => (string)__("Mago's automations"),
            'indexer_reindex_all_invalid' => (string)__('the reindexing of your catalog'),
            'sales_send_order_emails' => (string)__('sending order emails'),
            default => null,
        };
    }

    private function recordsName(): string
    {
        return match ($this->subject) {
            'orders' => (string)__('new orders'),
            'reviews' => (string)__('new reviews'),
            default => (string)__('new customer accounts'),
        };
    }

    public function describe(): string
    {
        return $this->type === self::CRON_JOB
            ? (string)__('%1 ran successfully in the last %2 hours', $this->name(), $this->maxHours)
            : (string)__('%1 came in during the last %2 hours', $this->name(), $this->maxHours);
    }

    /**
     * @return array{type: string, job_code?: string, records?: string, max_hours: int}
     */
    public function toArray(): array
    {
        return $this->type === self::CRON_JOB
            ? ['type' => $this->type, 'job_code' => $this->subject, 'max_hours' => $this->maxHours]
            : ['type' => $this->type, 'records' => $this->subject, 'max_hours' => $this->maxHours];
    }
}
