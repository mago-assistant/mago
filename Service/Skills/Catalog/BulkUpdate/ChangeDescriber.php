<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * A bulk update in the words the admin sees on the card and the job page: attribute labels, category
 * and file names, values as they were asked for ("Disabled", not the option id).
 */
class ChangeDescriber
{
    private const MAX_INSTRUCTIONS = 300;

    public function __construct(
        private readonly ChangeLabels $labels
    ) {
    }

    /**
     * @param ProductChange $change The change as asked for, before values were turned into option ids
     */
    public function describe(ProductChange $change, string $fileName = ''): string
    {
        return implode('; ', array_filter(array_merge(
            array_map(
                fn (string $code, ?string $value): string => sprintf(
                    '%s = %s',
                    $this->labels->field($code),
                    $this->labels->value($code, $value) ?? (string)__('(empty)')
                ),
                array_keys($change->values),
                array_values($change->values)
            ),
            [
                $this->priceAdjustment($change->priceAdjustment),
                $change->categoryChange === null ? null : (string)__(
                    'Categories: %1 %2',
                    $change->categoryChange->mode,
                    $this->labels->categories($change->categoryChange->categoryIds)
                ),
                $change->fileValues === null ? null : (string)__(
                    '%1 from "%2", column "%3"',
                    $this->labels->field($change->fileValues->attribute),
                    $fileName === '' ? (string)__('data file #%1', $change->fileValues->fileId) : $fileName,
                    $change->fileValues->valueColumn
                ),
                $this->textGeneration($change->textGeneration),
                $change->tierPriceChange?->describe(),
            ]
        )));
    }

    public function scope(ProductChange $change): string
    {
        return match (true) {
            $change->isClearingStoreValues => (string)__('Applies to: all store views. Store views that had their own value lose it and show the new value.'),
            $change->storeId === ProductChange::STORE_ALL && $this->labels->isGlobal($change->attributeCodes()) => (string)__('Applies to: all store views'),
            $change->attributeCodes() === [] && $change->tierPriceChange === null && $change->categoryChange !== null
                => (string)__('Applies to: all store views (categories are the same in every store view)'),
            default => (string)__('Applies to: %1', $this->labels->scope($change->storeId)),
        };
    }

    private function priceAdjustment(?PriceAdjustment $adjustment): ?string
    {
        if ($adjustment === null) {
            return null;
        }

        $step = $adjustment->percent !== null ? sprintf('%g%%', abs($adjustment->percent)) : sprintf('%.2f', abs((float)$adjustment->amount));
        $isLower = ($adjustment->percent ?? (float)$adjustment->amount) < 0;
        if ($adjustment->attribute === $adjustment->basedOn) {
            return (string)($isLower
                ? __('%1 lowered by %2', $this->labels->field($adjustment->attribute), $step)
                : __('%1 raised by %2', $this->labels->field($adjustment->attribute), $step));
        }

        return (string)($isLower
            ? __('%1 set to %2 minus %3', $this->labels->field($adjustment->attribute), $this->labels->field($adjustment->basedOn), $step)
            : __('%1 set to %2 plus %3', $this->labels->field($adjustment->attribute), $this->labels->field($adjustment->basedOn), $step));
    }

    private function textGeneration(?TextGeneration $generation): ?string
    {
        if ($generation === null) {
            return null;
        }

        return (string)($generation->isOverwriting ? __('%1 written by AI, replacing existing text: "%2"',
            $this->labels->field($generation->attribute),
            mb_strimwidth($generation->instructions, 0, self::MAX_INSTRUCTIONS, '…')) : __('%1 written by AI where it is empty: "%2"',
            $this->labels->field($generation->attribute),
            mb_strimwidth($generation->instructions, 0, self::MAX_INSTRUCTIONS, '…')));
    }
}
