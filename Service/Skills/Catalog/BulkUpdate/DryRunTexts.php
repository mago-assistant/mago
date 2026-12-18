<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Keeps dry-run texts in Magento's cache for two hours: long enough to read them, change nothing and
 * confirm; after that a new preview writes new ones. The plan id covers the selection, the
 * instructions and the products, so a changed instruction never reuses old texts.
 */
class DryRunTexts implements DryRunTextsInterface
{
    private const KEY_PREFIX = 'mago_dry_run_';
    private const LIFETIME_SECONDS = 7200;

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly Json $json
    ) {
    }

    public function save(string $planId, array $texts): void
    {
        $this->cache->save(
            (string)$this->json->serialize(array_map(static fn (DryRunText $text): array => $text->toArray(), $texts)),
            self::KEY_PREFIX . $planId,
            [],
            self::LIFETIME_SECONDS
        );
    }

    public function has(string $planId): bool
    {
        return is_string($this->cache->load(self::KEY_PREFIX . $planId));
    }

    public function forPlan(string $planId): array
    {
        $stored = $this->cache->load(self::KEY_PREFIX . $planId);
        $rows = is_string($stored) && $stored !== '' ? $this->json->unserialize($stored) : [];
        $texts = array_map(
            static fn (array $row): DryRunText => DryRunText::fromArray($row),
            array_values(array_filter(is_array($rows) ? $rows : [], 'is_array'))
        );

        return array_combine(array_map(static fn (DryRunText $text): int => $text->productId, $texts), $texts);
    }
}
