<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

interface TextWriterInterface
{
    /**
     * Have the AI write one text from one product's data. No tools: the model can only answer with
     * text, so a product description that reads like an instruction cannot make it do anything.
     *
     * @param array<string, mixed> $product The product data the text is based on
     * @throws BulkUpdateException When no usable answer came back
     */
    public function write(TextGeneration $generation, TextRules $rules, string $attributeLabel, array $product, int $adminUserId): WrittenText;

    /**
     * Have the AI fix a text that broke a rule, e.g. one that is a few characters too long
     *
     * @param array<string, mixed> $product The same product data as the first try
     * @param string $problem What is wrong with the previous text, in one sentence
     * @throws BulkUpdateException When no usable answer came back
     */
    public function revise(
        TextGeneration $generation,
        TextRules $rules,
        string $attributeLabel,
        array $product,
        int $adminUserId,
        WrittenText $previous,
        string $problem
    ): WrittenText;
}
