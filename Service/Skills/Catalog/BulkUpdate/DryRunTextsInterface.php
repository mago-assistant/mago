<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * The texts a dry run wrote for a plan, kept so the confirmation card shows the same texts and the
 * job saves them instead of asking the AI again
 */
interface DryRunTextsInterface
{
    /**
     * @param list<DryRunText> $texts
     */
    public function save(string $planId, array $texts): void;

    /**
     * Whether the plan had its dry run, also one that wrote nothing because every product keeps its text
     */
    public function has(string $planId): bool;

    /**
     * @return array<int, DryRunText> by product id; empty when the plan had no dry run or it expired
     */
    public function forPlan(string $planId): array;
}
