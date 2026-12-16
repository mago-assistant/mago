<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\ChangeLog;

use MagoAssistant\Mago\Api\Job\FieldChange;

/**
 * What one item of a job wrote, as the Change Log recorded it
 */
final class AppliedChange
{
    /**
     * @param list<FieldChange> $changes
     */
    public function __construct(
        public readonly string $entityRef,
        public readonly string $label,
        public readonly int $storeId,
        public readonly array $changes
    ) {
    }
}
