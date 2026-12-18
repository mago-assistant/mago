<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * The best-selling products of the last N days, by quantity or revenue
 */
final class TopSellers
{
    public const METRIC_QTY = 'qty';
    public const METRIC_REVENUE = 'revenue';

    private const MAX_DAYS = 365;
    private const MAX_LIMIT = 1000;

    private function __construct(
        public readonly int $days,
        public readonly int $limit,
        public readonly string $metric
    ) {
    }

    /**
     * @param array<string, mixed> $params
     * @throws BulkUpdateException
     */
    public static function fromArray(array $params): self
    {
        $days = (int)($params['days'] ?? 30);
        $limit = (int)($params['limit'] ?? 0);
        $metric = (string)($params['metric'] ?? self::METRIC_QTY);

        if ($days < 1 || $days > self::MAX_DAYS) {
            throw BulkUpdateException::because(sprintf('top_sellers.days must be between 1 and %d.', self::MAX_DAYS));
        }
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw BulkUpdateException::because(sprintf('top_sellers.limit must be between 1 and %d.', self::MAX_LIMIT));
        }
        if (!in_array($metric, [self::METRIC_QTY, self::METRIC_REVENUE], true)) {
            throw BulkUpdateException::because('top_sellers.metric must be "qty" or "revenue".');
        }

        return new self($days, $limit, $metric);
    }

    /**
     * @return array{days: int, limit: int, metric: string}
     */
    public function toArray(): array
    {
        return ['days' => $this->days, 'limit' => $this->limit, 'metric' => $this->metric];
    }
}
