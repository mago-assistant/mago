<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use Magento\CatalogRule\Model\Rule\Job;

/**
 * Counts how often every rule was marked for a full reindex instead of invalidating an indexer
 */
class FakeCatalogRuleJob extends Job
{
    private int $applyAllCount = 0;

    public function __construct()
    {
    }

    public function applyAll(): self
    {
        $this->applyAllCount++;

        return $this;
    }

    public function applyAllCount(): int
    {
        return $this->applyAllCount;
    }
}
