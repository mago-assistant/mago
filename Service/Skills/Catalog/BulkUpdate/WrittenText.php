<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

final class WrittenText
{
    public function __construct(
        public readonly string $text,
        public readonly string $language,
        public readonly int $tokens
    ) {
    }
}
