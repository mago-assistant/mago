<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * A text the AI wrote for one product, and what is still wrong with it when it broke a rule twice
 */
final class DryRunText
{
    public function __construct(
        public readonly int $productId,
        public readonly string $text,
        public readonly ?string $problem,
        public readonly int $tokens = 0
    ) {
    }

    public function isUsable(): bool
    {
        return $this->problem === null;
    }

    /**
     * @return array{product_id: int, text: string, problem: ?string}
     */
    public function toArray(): array
    {
        return ['product_id' => $this->productId, 'text' => $this->text, 'problem' => $this->problem];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self((int)($data['product_id'] ?? 0), (string)($data['text'] ?? ''), isset($data['problem']) ? (string)$data['problem'] : null);
    }
}
