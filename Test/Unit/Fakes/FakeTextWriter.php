<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\BulkUpdateException;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\TextGeneration;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\TextRules;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\TextWriterInterface;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\WrittenText;

/**
 * Answers every request with the same text, and records the product data it was given
 */
final class FakeTextWriter implements TextWriterInterface
{
    /** @var list<array<string, mixed>> */
    private array $products = [];

    private ?string $failure = null;

    private ?string $revisedText = null;

    /** @var list<string> */
    private array $problems = [];

    public function __construct(
        private string $text = 'A sturdy bag for every day.',
        private string $language = 'en',
        private readonly int $tokens = 250
    ) {
    }

    public function answering(string $text, string $language = 'en'): self
    {
        $this->text = $text;
        $this->language = $language;

        return $this;
    }

    /**
     * What the AI answers when asked to fix its text; without this it repeats the same text
     */
    public function answeringOnRevision(string $text): self
    {
        $this->revisedText = $text;

        return $this;
    }

    public function revise(
        TextGeneration $generation,
        TextRules $rules,
        string $attributeLabel,
        array $product,
        int $adminUserId,
        WrittenText $previous,
        string $problem
    ): WrittenText {
        $this->problems[] = $problem;

        return new WrittenText($this->revisedText ?? $previous->text, $this->language, $this->tokens);
    }

    /**
     * @return list<string> What the AI was asked to fix
     */
    public function problems(): array
    {
        return $this->problems;
    }

    public function givenNoUsableAnswer(string $reason): self
    {
        $this->failure = $reason;

        return $this;
    }

    public function write(TextGeneration $generation, TextRules $rules, string $attributeLabel, array $product, int $adminUserId): WrittenText
    {
        $this->products[] = $product;
        if ($this->failure !== null) {
            throw BulkUpdateException::because($this->failure);
        }

        return new WrittenText($this->text, $this->language, $this->tokens);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function products(): array
    {
        return $this->products;
    }
}
