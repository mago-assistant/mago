<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * The names an admin sees for the kinds of automation
 */
class AutomationTypes implements OptionSourceInterface
{
    /**
     * @param array<string, string> $labels automation type => label, translated by di.xml (translate="true")
     * @param array<string, string> $changeExamples automation type => a change an admin could ask for in the
     *        chat, translated the same way
     */
    public function __construct(
        private readonly array $labels = [],
        private readonly array $changeExamples = []
    ) {
    }

    public function changeExample(string $type): string
    {
        return $this->changeExamples[$type] ?? (string)__('Run it every morning at 7:00 instead');
    }

    public function label(string $type): string
    {
        return $this->labels[$type] ?? $type;
    }

    public function toOptionArray(): array
    {
        return array_map(
            static fn (string $type, string $label): array => ['value' => $type, 'label' => $label],
            array_keys($this->labels),
            array_values($this->labels)
        );
    }
}
