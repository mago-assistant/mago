<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Notification;

use Magento\Framework\Escaper;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Turns an answer as Mago writes it (Markdown with ```mago answer widgets) into plain HTML an email
 * client shows: paragraphs, headings, lists, bold, links, and the widgets that carry numbers
 * (tables, figures, ranked lists, callouts) as tables and paragraphs. Everything is escaped; a widget
 * an email cannot show is left out.
 */
class MarkdownEmail
{
    private const WIDGET_FENCE = 'mago';
    private const CELL_STYLE = 'border:1px solid #ddd;padding:6px 10px;text-align:left;vertical-align:top;';

    public function __construct(
        private readonly Escaper $escaper,
        private readonly Json $json
    ) {
    }

    public function toHtml(string $markdown): string
    {
        return implode("\n", array_map($this->block(...), $this->blocks(str_replace("\r\n", "\n", $markdown))));
    }

    /**
     * @return list<array{type: string, text: string, lang?: string}>
     */
    private function blocks(string $markdown): array
    {
        $blocks = [];
        $lines = explode("\n", $markdown);
        $paragraph = [];
        for ($index = 0, $count = count($lines); $index < $count; $index++) {
            $line = $lines[$index];
            if (preg_match('/^```(\w*)\s*$/', $line, $fence) === 1) {
                $blocks = $this->flush($blocks, $paragraph);
                $paragraph = [];
                $body = [];
                while (++$index < $count && !str_starts_with($lines[$index], '```')) {
                    $body[] = $lines[$index];
                }
                $blocks[] = ['type' => 'fence', 'text' => implode("\n", $body), 'lang' => $fence[1]];
                continue;
            }
            if (trim($line) === '') {
                $blocks = $this->flush($blocks, $paragraph);
                $paragraph = [];
                continue;
            }
            $paragraph[] = $line;
        }

        return $this->flush($blocks, $paragraph);
    }

    /**
     * @param list<array{type: string, text: string, lang?: string}> $blocks
     * @param list<string> $lines
     * @return list<array{type: string, text: string, lang?: string}>
     */
    private function flush(array $blocks, array $lines): array
    {
        if ($lines !== []) {
            $blocks[] = ['type' => 'text', 'text' => implode("\n", $lines)];
        }

        return $blocks;
    }

    /**
     * @param array{type: string, text: string, lang?: string} $block
     */
    private function block(array $block): string
    {
        if ($block['type'] === 'fence') {
            return ($block['lang'] ?? '') === self::WIDGET_FENCE
                ? $this->widgets($block['text'])
                : '<pre>' . $this->escaper->escapeHtml($block['text']) . '</pre>';
        }

        $lines = explode("\n", $block['text']);
        if (preg_match('/^(#{1,4})\s+(.*)$/', $lines[0], $heading) === 1 && count($lines) === 1) {
            $level = min(4, strlen($heading[1]) + 1);

            return sprintf('<h%d>%s</h%d>', $level, $this->inline($heading[2]), $level);
        }
        if (array_filter($lines, static fn (string $line): bool => preg_match('/^\s*([-*]|\d+\.)\s+/', $line) !== 1) === []) {
            $tag = preg_match('/^\s*\d+\./', $lines[0]) === 1 ? 'ol' : 'ul';

            return sprintf('<%s>%s</%s>', $tag, implode('', array_map(
                fn (string $line): string => '<li>' . $this->inline((string)preg_replace('/^\s*([-*]|\d+\.)\s+/', '', $line)) . '</li>',
                $lines
            )), $tag);
        }

        return '<p>' . implode('<br>', array_map($this->inline(...), $lines)) . '</p>';
    }

    private function inline(string $text): string
    {
        $html = $this->escaper->escapeHtml($text);
        $html = (string)preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $html);
        $html = (string)preg_replace('/(?<![*\w])\*(?!\s)(.+?)(?<!\s)\*(?!\w)/', '<em>$1</em>', $html);
        $html = (string)preg_replace('/`([^`]+)`/', '<code>$1</code>', $html);

        return (string)preg_replace('/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/', '<a href="$2">$1</a>', $html);
    }

    private function widgets(string $json): string
    {
        try {
            $decoded = $this->json->unserialize($json);
        } catch (\InvalidArgumentException) {
            return '';
        }
        if (!is_array($decoded)) {
            return '';
        }
        $widgets = array_is_list($decoded) ? $decoded : [$decoded];

        return implode("\n", array_map(
            fn (mixed $widget): string => is_array($widget) ? $this->widget($widget) : '',
            $widgets
        ));
    }

    /**
     * @param array<string, mixed> $widget
     */
    private function widget(array $widget): string
    {
        return match ($widget['type'] ?? '') {
            'table' => $this->table($widget),
            'stat' => $this->stats([$widget]),
            'stats' => $this->stats(is_array($widget['items'] ?? null) ? $widget['items'] : []),
            'rankedBars', 'columns', 'composition', 'funnel' => $this->labelledValues($widget),
            'entityList' => $this->entityList($widget),
            'callout', 'empty' => '<p><strong>' . $this->text($widget['title'] ?? '') . '</strong> ' . $this->text($widget['text'] ?? '') . '</p>',
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $widget
     */
    private function table(array $widget): string
    {
        $columns = array_values(array_filter(is_array($widget['columns'] ?? null) ? $widget['columns'] : [], 'is_array'));
        $rows = array_values(array_filter(is_array($widget['rows'] ?? null) ? $widget['rows'] : [], 'is_array'));
        $labels = array_map(fn (array $column): string => $this->text($column['label'] ?? ''), $columns);
        $head = implode('', array_map(
            static fn (string $label): string => '<th style="' . self::CELL_STYLE . '">' . $label . '</th>',
            $labels
        ));
        $body = implode('', array_map(
            fn (array $row): string => '<tr>' . implode('', array_map(
                fn (array $column): string => '<td style="' . self::CELL_STYLE . '">' . $this->text($row[$column['key'] ?? ''] ?? '') . '</td>',
                $columns
            )) . '</tr>',
            $rows
        ));

        $thead = implode('', $labels) === '' ? '' : '<thead><tr>' . $head . '</tr></thead>';

        return '<table style="border-collapse:collapse;margin:8px 0;">' . $thead . '<tbody>' . $body . '</tbody></table>';
    }

    /**
     * @param array<int, mixed> $items
     */
    private function stats(array $items): string
    {
        return implode('', array_map(
            fn (mixed $stat): string => is_array($stat)
                ? '<p>' . $this->text($stat['label'] ?? '') . ': <strong>' . $this->text($stat['value'] ?? '') . '</strong>'
                    . $this->delta($stat['delta'] ?? null) . '</p>'
                : '',
            $items
        ));
    }

    /**
     * " (▲ 12.4% vs last week)": the change with its direction, which the figure alone does not show
     */
    private function delta(mixed $delta): string
    {
        if (!is_array($delta)) {
            return is_scalar($delta) && (string)$delta !== '' ? ' (' . $this->text($delta) . ')' : '';
        }

        $arrow = match ($delta['direction'] ?? '') {
            'up' => '▲ ',
            'down' => '▼ ',
            default => '',
        };
        $suffix = ($delta['suffix'] ?? '') === '' ? '' : ' ' . $this->text($delta['suffix']);

        return ' (' . $arrow . $this->text($delta['value'] ?? '') . $suffix . ')';
    }

    /**
     * @param array<string, mixed> $widget
     */
    private function labelledValues(array $widget): string
    {
        $items = $widget['items'] ?? $widget['points'] ?? $widget['segments'] ?? $widget['steps'] ?? [];
        $currency = is_string($widget['currency'] ?? null) ? $widget['currency'] : '';
        $rows = array_map(
            fn (mixed $item): array => is_array($item)
                ? ['label' => $item['label'] ?? '', 'value' => $this->amount($item['value'] ?? '', $currency)]
                : [],
            is_array($items) ? $items : []
        );

        return $this->table([
            'columns' => [
                ['key' => 'label', 'label' => (string)__('Item')],
                ['key' => 'value', 'label' => is_string($widget['label'] ?? null) && $widget['label'] !== '' ? $widget['label'] : (string)__('Value')],
            ],
            'rows' => array_values(array_filter($rows)),
        ]);
    }

    /**
     * A bare number from a chart, as an amount when the chart says it is money: "EUR 1,666.95"
     */
    private function amount(mixed $value, string $currency): mixed
    {
        if ($currency === '' || !is_numeric($value)) {
            return $value;
        }

        return $currency . ' ' . number_format((float)$value, 2, '.', ',');
    }

    /**
     * @param array<string, mixed> $widget
     */
    private function entityList(array $widget): string
    {
        $items = is_array($widget['items'] ?? null) ? $widget['items'] : [];

        return '<ul>' . implode('', array_map(
            fn (mixed $item): string => is_array($item)
                ? '<li><strong>' . $this->text($item['title'] ?? '') . '</strong> ' . $this->text($item['subtitle'] ?? $item['meta'] ?? '') . '</li>'
                : '',
            $items
        )) . '</ul>';
    }

    /**
     * A widget value: text, a number, or an object with "text" or "value"
     */
    private function text(mixed $value): string
    {
        if (is_array($value)) {
            $value = $value['text'] ?? $value['value'] ?? $value['label'] ?? '';
        }

        return is_scalar($value) ? $this->escaper->escapeHtml((string)$value) : '';
    }
}
