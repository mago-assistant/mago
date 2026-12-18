<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * A text the AI writes for every selected product, into one attribute, following the merchant's
 * instructions. Existing text is kept unless overwrite is asked for. With review, every text waits for
 * the admin's approval before it is saved.
 */
final class TextGeneration
{
    private const MAX_INSTRUCTIONS_LENGTH = 2000;
    private const MIN_LENGTH = 10;

    private function __construct(
        public readonly string $attribute,
        public readonly string $instructions,
        public readonly bool $isOverwriting,
        public readonly bool $isReviewed,
        public readonly ?int $maxLength
    ) {
    }

    /**
     * @param array<string, mixed> $params
     * @throws BulkUpdateException
     */
    public static function fromArray(array $params): self
    {
        $maxLength = isset($params['max_length']) && is_numeric($params['max_length']) ? (int)$params['max_length'] : null;
        $generation = new self(
            trim((string)($params['attribute'] ?? '')),
            trim((string)($params['instructions'] ?? '')),
            ($params['overwrite'] ?? false) === true,
            ($params['review'] ?? false) === true,
            $maxLength
        );

        if ($generation->attribute === '' || $generation->instructions === '') {
            throw BulkUpdateException::because('generate_text needs an attribute and instructions.');
        }
        if (mb_strlen($generation->instructions) > self::MAX_INSTRUCTIONS_LENGTH) {
            throw BulkUpdateException::because(sprintf('The instructions take at most %d characters.', self::MAX_INSTRUCTIONS_LENGTH));
        }
        if ($maxLength !== null && $maxLength < self::MIN_LENGTH) {
            throw BulkUpdateException::because(sprintf('max_length must be at least %d.', self::MIN_LENGTH));
        }

        return $generation;
    }

    public function describe(): string
    {
        return sprintf(
            '%s written by AI%s: "%s"',
            $this->attribute,
            $this->isOverwriting ? ', replacing existing text' : ' where empty',
            mb_strimwidth($this->instructions, 0, 120, '…')
        );
    }

    /**
     * @return array{attribute: string, instructions: string, overwrite: bool, review: bool, max_length: ?int}
     */
    public function toArray(): array
    {
        return [
            'attribute' => $this->attribute,
            'instructions' => $this->instructions,
            'overwrite' => $this->isOverwriting,
            'review' => $this->isReviewed,
            'max_length' => $this->maxLength,
        ];
    }
}
