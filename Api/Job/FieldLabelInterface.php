<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Job;

/**
 * The name an admin knows for a field a job changed, e.g. "Meta Description" for meta_description
 */
interface FieldLabelInterface
{
    public function field(string $code): string;

    /**
     * A stored value as the admin knows it, e.g. "Disabled" for status 2; other values unchanged
     */
    public function value(string $code, ?string $value): ?string;

    /**
     * For a field whose value is a set, such as categories, what changed in words; otherwise empty
     */
    public function difference(string $code, ?string $before, ?string $after): string;
}
