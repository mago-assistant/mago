<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Job;

final class JobItem
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public readonly int $id,
        public readonly int $jobId,
        public readonly string $entityType,
        public readonly string $entityRef,
        public readonly array $payload,
        public readonly ItemStatus $status,
        public readonly string $label = ''
    ) {
    }
}
