<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Job;

/**
 * One field of one entity, before and after. A change made in a single store view names it, and says
 * when the old value was not the store view's own but inherited from the default: undoing it then
 * means following the default again, not pinning the old value. A store view value that was removed
 * has no new value.
 */
final class FieldChange
{
    public function __construct(
        public readonly string $field,
        public readonly ?string $oldValue,
        public readonly ?string $newValue,
        public readonly ?int $storeId = null,
        public readonly bool $isOldInherited = false
    ) {
    }

    /**
     * @param array<string, mixed> $change As stored by toArray()
     */
    public static function fromArray(array $change): self
    {
        return new self(
            (string)($change['field'] ?? ''),
            isset($change['old']) && is_scalar($change['old']) ? (string)$change['old'] : null,
            isset($change['new']) && is_scalar($change['new']) ? (string)$change['new'] : null,
            isset($change['store_id']) ? (int)$change['store_id'] : null,
            ($change['inherited'] ?? false) === true
        );
    }

    /**
     * @return array{field: string, old: ?string, new: ?string, store_id?: int, inherited?: true}
     */
    public function toArray(): array
    {
        return ['field' => $this->field, 'old' => $this->oldValue, 'new' => $this->newValue]
            + ($this->storeId === null ? [] : ['store_id' => $this->storeId])
            + ($this->isOldInherited ? ['inherited' => true] : []);
    }
}
