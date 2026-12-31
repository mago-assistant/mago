<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\DryRunText;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\DryRunTextsInterface;

final class FakeDryRunTexts implements DryRunTextsInterface
{
    /** @var array<string, list<DryRunText>> */
    private array $plans = [];

    public function save(string $planId, array $texts): void
    {
        $this->plans[$planId] = $texts;
    }

    public function has(string $planId): bool
    {
        return array_key_exists($planId, $this->plans);
    }

    /**
     * The plan's dry run is gone, as after a cache flush
     */
    public function forget(string $planId): void
    {
        unset($this->plans[$planId]);
    }

    public function forPlan(string $planId): array
    {
        $texts = $this->plans[$planId] ?? [];

        return array_combine(array_map(static fn (DryRunText $text): int => $text->productId, $texts), $texts);
    }

    /**
     * @return list<string> The plans that got a dry run, in order
     */
    public function plans(): array
    {
        return array_keys($this->plans);
    }
}
