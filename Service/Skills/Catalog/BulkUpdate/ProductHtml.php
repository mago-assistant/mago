<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * The simple formatting a product text may have: what the job page renders as formatting, and what
 * Mago lets the AI use when it writes a text
 */
final class ProductHtml
{
    public const ALLOWED_TAGS = ['p', 'br', 'ul', 'ol', 'li', 'strong', 'em', 'b', 'i', 'h2', 'h3'];
}
