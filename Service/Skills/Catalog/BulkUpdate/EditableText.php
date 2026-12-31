<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * The text field of a job's proposals an admin may edit, and the rules an edit must follow
 */
final class EditableText
{
    public function __construct(
        public readonly string $field,
        public readonly TextRules $rules
    ) {
    }
}
