<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Job;

final class NewJobItem
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public readonly string $entityType,
        public readonly string $entityRef,
        public readonly array $payload = [],
        public readonly string $label = ''
    ) {
    }
}
