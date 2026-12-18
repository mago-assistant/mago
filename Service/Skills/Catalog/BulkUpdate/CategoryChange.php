<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

final class CategoryChange
{
    public const MODE_ADD = 'add';
    public const MODE_REMOVE = 'remove';
    public const MODE_REPLACE = 'replace';

    /**
     * @param list<int> $categoryIds
     */
    private function __construct(
        public readonly string $mode,
        public readonly array $categoryIds
    ) {
    }

    /**
     * @param array<string, mixed> $params
     * @throws BulkUpdateException
     */
    public static function fromArray(array $params): self
    {
        $mode = (string)($params['mode'] ?? '');
        $categoryIds = array_values(array_unique(array_filter(
            array_map('intval', (array)($params['category_ids'] ?? [])),
            static fn (int $id): bool => $id > 0
        )));

        if (!in_array($mode, [self::MODE_ADD, self::MODE_REMOVE, self::MODE_REPLACE], true)) {
            throw BulkUpdateException::because('categories.mode must be "add", "remove" or "replace".');
        }
        if ($categoryIds === [] && $mode !== self::MODE_REPLACE) {
            throw BulkUpdateException::because('categories.category_ids names no category.');
        }

        return new self($mode, $categoryIds);
    }

    /**
     * @param list<int> $current
     * @return list<int>
     */
    public function apply(array $current): array
    {
        $result = match ($this->mode) {
            self::MODE_ADD => array_unique(array_merge($current, $this->categoryIds)),
            self::MODE_REMOVE => array_diff($current, $this->categoryIds),
            default => $this->categoryIds,
        };
        sort($result);

        return array_values($result);
    }

    /**
     * @return array{mode: string, category_ids: list<int>}
     */
    public function toArray(): array
    {
        return ['mode' => $this->mode, 'category_ids' => $this->categoryIds];
    }
}
