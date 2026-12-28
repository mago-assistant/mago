<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\ProductLinks;

use LogicException;
use MagoAssistant\Mago\Api\Tool\ToolError;

/**
 * What a write call would do, or why it would not: the refusal, or the changes and the products
 * they touch.
 */
final readonly class LinkPlan
{
    public const MAX_CHANGES = 200;

    private function __construct(
        private ?string $refusal,
        private ?LinkChangeSet $changes,
        public CatalogProducts $products,
        private ?ToolError $code = null
    ) {
    }

    /**
     * @param ToolError|null $code When given, the model gets the code's sentence instead of $reason
     */
    public static function refused(string $reason, ?ToolError $code = null): self
    {
        return new self($reason, null, new CatalogProducts([]), $code);
    }

    public static function of(LinkChangeSet $changes, CatalogProducts $products): self
    {
        $count = $changes->changeCount();
        if ($count > self::MAX_CHANGES) {
            return self::refused(
                'This would change ' . $count . ' product links. The limit is ' . self::MAX_CHANGES
                . ' per call. Narrow the request to fewer links.'
            );
        }

        return new self(null, $changes, $products);
    }

    public function refusal(): ?string
    {
        return $this->refusal;
    }

    /**
     * The refusal as a tool result, or null when the plan can be carried out
     *
     * @return array{error: string, error_code?: string}|null
     */
    public function refusalResult(): ?array
    {
        if ($this->refusal === null) {
            return null;
        }

        return ['error' => $this->refusal] + ($this->code === null ? [] : ['error_code' => $this->code->value]);
    }

    public function changes(): LinkChangeSet
    {
        return $this->changes ?? throw new LogicException('A refused plan has no changes: ' . $this->refusal);
    }
}
