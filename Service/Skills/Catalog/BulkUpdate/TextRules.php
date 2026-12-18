<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * What a written text must meet before it is saved: a maximum length, HTML or not, and the language
 * of the store view. Checked in PHP for every text, whatever the model says about it.
 */
final class TextRules
{
    private const MARGIN_RATIO = 0.07;
    private const MIN_MARGIN = 3;

    /** Lengths search engines and the storefront show without cutting off */
    private const LENGTHS = [
        'meta_title' => 70,
        'meta_description' => 160,
        'meta_keyword' => 255,
        'short_description' => 2000,
        'description' => 10000,
    ];
    private const VARCHAR_LENGTH = 255;
    private const TEXT_LENGTH = 5000;

    private const FORBIDDEN_PHRASES = ['as an ai', 'language model', 'lorem ipsum', '[product', '{{', 'i cannot', "i can't"];

    private function __construct(
        public readonly int $maxLength,
        public readonly bool $allowsHtml,
        public readonly string $language
    ) {
    }

    /**
     * What to ask the AI for: a little under the limit, because it counts characters poorly
     */
    public function targetLength(): int
    {
        return $this->maxLength - max(self::MIN_MARGIN, (int)ceil($this->maxLength * self::MARGIN_RATIO));
    }

    public static function for(AttributeInfo $attribute, TextGeneration $generation, string $language): self
    {
        $limit = self::LENGTHS[$attribute->code]
            ?? ($attribute->backendType === 'varchar' ? self::VARCHAR_LENGTH : self::TEXT_LENGTH);

        return new self(
            min($limit, $generation->maxLength ?? $limit),
            $attribute->frontendInput === 'textarea' && $attribute->backendType === 'text',
            $language
        );
    }

    /**
     * Why the text cannot be saved, or null when it can
     */
    public function violation(string $text, string $language): ?string
    {
        $lower = mb_strtolower($text);

        return match (true) {
            trim($text) === '' => 'The AI returned no text.',
            mb_strlen($text) > $this->maxLength => sprintf('The text has %d characters, more than the %d this job allows.', mb_strlen($text), $this->maxLength),
            strtolower(substr($language, 0, 2)) !== strtolower(substr($this->language, 0, 2)) => sprintf(
                'The text is in "%s", not in the store view\'s language "%s".',
                $language,
                $this->language
            ),
            $this->hasForbiddenHtml($text) => $this->allowsHtml
                ? 'The text has HTML other than simple formatting.'
                : 'The text has HTML, which this attribute does not show.',
            array_filter(self::FORBIDDEN_PHRASES, static fn (string $phrase): bool => str_contains($lower, $phrase)) !== [] =>
                'The text reads like a placeholder or a message from the AI, not product copy.',
            default => null,
        };
    }

    public function describe(): string
    {
        return sprintf(
            'at most %d characters, %s, in %s',
            $this->maxLength,
            $this->allowsHtml ? 'simple HTML allowed' : 'no HTML',
            ChangeLabels::language($this->language)
        );
    }

    private function hasForbiddenHtml(string $text): bool
    {
        if (preg_match('/<[a-z!\/]/i', $text) !== 1) {
            return false;
        }
        if (!$this->allowsHtml) {
            return true;
        }

        $allowed = '<' . implode('><', ProductHtml::ALLOWED_TAGS) . '>';

        return strip_tags($text, $allowed) !== $text || preg_match('/<[a-z0-9]+\s+[^>]*>/i', $text) === 1;
    }
}
