<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\StoreManagerInterface;
use MagoAssistant\Mago\Api\Job\FieldLabelInterface;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Model\Job\JobItemRepository;

/**
 * The changes stored with a change log entry as one readable line: "price: 19.95 → 17.95".
 */
class ChangeSummary
{
    private const EMPTY_VALUE = '(empty)';
    public const MAX_VALUE_LENGTH = 80;

    public function __construct(
        private readonly Json $json,
        private readonly FieldLabelInterface $labels,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @param bool $isWritten False for an outcome whose new value never reached the entity
     */
    public function summarise(?string $changesJson, int $maxValueLength = self::MAX_VALUE_LENGTH, bool $isWritten = true): string
    {
        if ($changesJson === null || $changesJson === '') {
            return '';
        }

        try {
            $changes = $this->json->unserialize($changesJson);
        } catch (\InvalidArgumentException) {
            return '';
        }

        return is_array($changes)
            ? implode('; ', array_map(
                fn (array $change): string => $this->describe($change, $maxValueLength, $isWritten),
                array_filter($changes, 'is_array')
            ))
            : '';
    }

    /**
     * What a job item changed, or for a proposal, what it would change. A proposal that still waits
     * is always shown from itself: after a Retry the Change Log still holds the failed attempt, and
     * the admin must approve exactly the text that gets saved.
     *
     * @param array<string, mixed> $item A row of JobItemList: status, payload (JSON) and changes (JSON)
     * @return list<array{field: string, label: string, old: ?string, new: ?string, difference: string}>
     */
    public function ofItem(array $item): array
    {
        $proposed = $this->proposedChanges($item);
        $isWaiting = in_array((string)($item['status'] ?? ''), [ItemStatus::Proposed->value, ItemStatus::Approved->value], true);
        if ($isWaiting && $proposed !== []) {
            return $proposed;
        }
        $logged = $this->changes(isset($item['changes']) ? (string)$item['changes'] : null);

        return $logged !== [] ? $logged : $proposed;
    }

    /**
     * @param array<string, mixed> $item
     * @return list<array{field: string, label: string, old: ?string, new: ?string, difference: string}>
     */
    private function proposedChanges(array $item): array
    {
        try {
            $payload = is_string($item['payload'] ?? null) && $item['payload'] !== '' ? $this->json->unserialize($item['payload']) : null;
        } catch (\InvalidArgumentException) {
            return [];
        }
        $proposed = is_array($payload) ? ($payload[JobItemRepository::PROPOSED_CHANGES] ?? null) : null;

        return is_array($proposed) ? $this->changes((string)$this->json->serialize($proposed)) : [];
    }

    /**
     * The stored changes one by one, for showing current and new value apart
     *
     * @return list<array{field: string, label: string, old: ?string, new: ?string, difference: string}>
     */
    public function changes(?string $changesJson): array
    {
        try {
            $changes = $changesJson === null || $changesJson === '' ? [] : $this->json->unserialize($changesJson);
        } catch (\InvalidArgumentException) {
            return [];
        }

        return is_array($changes) ? array_values(array_map(
            fn (array $change): array => [
                'field' => (string)($change['field'] ?? ''),
                'label' => $this->label($change),
                'old' => isset($change['old']) && is_scalar($change['old'])
                    ? $this->labels->value((string)($change['field'] ?? ''), (string)$change['old'])
                    : $this->followsDefault($change),
                'new' => isset($change['new']) && is_scalar($change['new'])
                    ? $this->labels->value((string)($change['field'] ?? ''), (string)$change['new'])
                    : $this->followsDefault($change),
                'difference' => $this->labels->difference(
                    (string)($change['field'] ?? ''),
                    isset($change['old']) && is_scalar($change['old']) ? (string)$change['old'] : null,
                    isset($change['new']) && is_scalar($change['new']) ? (string)$change['new'] : null
                ),
            ],
            array_filter($changes, 'is_array')
        )) : [];
    }

    /**
     * @param array<string, mixed> $change
     */
    private function describe(array $change, int $maxValueLength, bool $isWritten): string
    {
        $code = (string)($change['field'] ?? '');
        $field = $this->label($change);
        $difference = $this->labels->difference(
            $code,
            is_scalar($change['old'] ?? null) ? (string)$change['old'] : null,
            is_scalar($change['new'] ?? null) ? (string)$change['new'] : null
        );
        if ($difference !== '') {
            return $isWritten ? sprintf('%s: %s', $field, $difference) : (string)__('%1: not saved: %2', $field, $difference);
        }
        $new = $this->value($this->optionLabel($code, $change['new'] ?? null) ?? $this->followsDefault($change), $maxValueLength);
        $old = $this->value($this->optionLabel($code, $change['old'] ?? null) ?? $this->followsDefault($change), $maxValueLength);

        return $isWritten
            ? sprintf('%s: %s → %s', $field, $old, $new)
            : (string)__('%1: not saved: %2', $field, $new);
    }

    /**
     * "Meta Keywords" or, for a change in one store view, "Meta Keywords (Nederlands)"
     *
     * @param array<string, mixed> $change
     */
    private function label(array $change): string
    {
        $field = $this->labels->field((string)($change['field'] ?? ''));
        if (!isset($change['store_id'])) {
            return $field;
        }

        try {
            return sprintf('%s (%s)', $field, $this->storeManager->getStore((int)$change['store_id'])->getName());
        } catch (NoSuchEntityException) {
            return (string)__('%1 (store view %2)', $field, (int)$change['store_id']);
        }
    }

    /**
     * In one store view, no value means the store view shows the default
     *
     * @param array<string, mixed> $change
     */
    private function followsDefault(array $change): ?string
    {
        return isset($change['store_id']) ? (string)__('(uses the default)') : null;
    }

    private function optionLabel(string $code, mixed $value): mixed
    {
        return is_scalar($value) ? $this->labels->value($code, (string)$value) : $value;
    }

    private function value(mixed $value, int $maxValueLength): string
    {
        if ($value === null || $value === '') {
            return self::EMPTY_VALUE;
        }

        $text = is_scalar($value) ? trim(html_entity_decode(strip_tags((string)$value))) : (string)$this->json->serialize($value);

        return mb_strlen($text) > $maxValueLength ? mb_substr($text, 0, $maxValueLength) . '…' : $text;
    }
}
