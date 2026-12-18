<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Api\Job\FieldChange;
use MagoAssistant\Mago\Api\Job\ItemOutcome;
use MagoAssistant\Mago\Api\Job\JobItem;

/**
 * One product of a "write this text with AI" job: keep existing text unless asked to overwrite, have
 * the AI write the text, check it, then save it or propose it for review. An approved proposal is
 * saved without asking the AI again.
 */
class TextGenerationStep
{
    /** In a job's item: the text the dry run wrote for this product, which the admin saw before confirming */
    public const DRY_RUN_TEXT = 'dry_run_text';

    public function __construct(
        private readonly AttributeValues $attributeValues,
        private readonly ProductCatalogInterface $catalog,
        private readonly UpdatePlanner $planner,
        private readonly ProductFactsInterface $facts,
        private readonly TextWriterInterface $writer,
        private readonly StoreValueClearer $storeValueClearer
    ) {
    }

    /**
     * @throws BulkUpdateException When the attribute cannot take a written text
     */
    public function rules(TextGeneration $generation, int $storeId): TextRules
    {
        $attribute = $this->attributeValues->attribute($generation->attribute);
        if ($attribute->hasOptions() || !in_array($attribute->backendType, ['varchar', 'text'], true)) {
            throw BulkUpdateException::because(sprintf('"%s" is not a text attribute, so the AI cannot write it.', $generation->attribute));
        }

        return TextRules::for($attribute, $generation, $this->facts->language($storeId));
    }

    /**
     * Whether the product keeps its text because it has one and overwriting was not asked for
     */
    public function keepsExistingText(int $productId, ProductChange $change): bool
    {
        $generation = $change->textGeneration;
        if ($generation === null || $generation->isOverwriting) {
            return false;
        }

        $current = $this->catalog->attributeValues($productId, [$generation->attribute], $change->storeId)[$generation->attribute];

        return trim(strip_tags((string)$current)) !== '';
    }

    public function process(int $adminUserId, JobItem $item, ProductChange $change): ItemOutcome
    {
        $generation = $change->textGeneration ?? throw BulkUpdateException::because('This change writes no text.');
        $productId = (int)$item->entityRef;
        if (!$this->catalog->exists($productId)) {
            return ItemOutcome::skipped('The product no longer exists.');
        }
        if ($this->keepsExistingText($productId, $change)) {
            return ItemOutcome::skipped('Already has text, and replacing existing text was not asked for.');
        }

        $approved = $item->payload['proposal'][$generation->attribute] ?? null;
        if (is_string($approved)) {
            return $this->save($productId, $change, $approved);
        }
        $fromDryRun = $item->payload[self::DRY_RUN_TEXT] ?? null;
        if (is_string($fromDryRun)) {
            return $this->use($productId, $change, $fromDryRun);
        }

        try {
            $result = $this->write($adminUserId, $productId, $change);
        } catch (BulkUpdateException $exception) {
            return ItemOutcome::failed($exception->getMessage());
        }
        if ($result->problem !== null) {
            return ItemOutcome::failed(
                (string)__('Not saved: %1 The AI could not fix that in a second try.', $result->problem),
                [$this->currentChange($productId, $change, $result->text)]
            )->withAiTokens($result->tokens);
        }

        return $this->use($productId, $change, $result->text)->withAiTokens($result->tokens);
    }

    /**
     * Has the AI write the text for one product and checks it against the rules, with one more try
     * when it breaks one. Nothing is saved: the job and the dry run decide what happens with it.
     *
     * @throws BulkUpdateException When the AI cannot be asked
     */
    public function write(int $adminUserId, int $productId, ProductChange $change): DryRunText
    {
        $generation = $change->textGeneration ?? throw BulkUpdateException::because('This change writes no text.');
        $rules = $this->rules($generation, $change->storeId);
        $written = $this->writer->write(
            $generation,
            $rules,
            $this->attributeValues->attribute($generation->attribute)->label,
            $this->facts->facts($productId, $change->storeId),
            $adminUserId
        );

        $violation = $rules->violation($written->text, $written->language);
        if ($violation !== null) {
            [$written, $violation] = $this->tryAgain($generation, $rules, $productId, $change, $adminUserId, $written, $violation);
        }

        return new DryRunText($productId, $written->text, $violation, $written->tokens);
    }

    /**
     * A written text that passed the rules: proposed when the admin reviews every text, else saved
     */
    private function use(int $productId, ProductChange $change, string $text): ItemOutcome
    {
        return $change->textGeneration?->isReviewed === true ? $this->propose($productId, $change, $text) : $this->save($productId, $change, $text);
    }

    /**
     * One more try, telling the AI what was wrong. The tokens of both tries are counted.
     *
     * @return array{0: WrittenText, 1: ?string} The text to use and what is still wrong with it
     */
    private function tryAgain(
        TextGeneration $generation,
        TextRules $rules,
        int $productId,
        ProductChange $change,
        int $adminUserId,
        WrittenText $first,
        string $violation
    ): array {
        try {
            $second = $this->writer->revise(
                $generation,
                $rules,
                $this->attributeValues->attribute($generation->attribute)->label,
                $this->facts->facts($productId, $change->storeId),
                $adminUserId,
                $first,
                $violation
            );
        } catch (BulkUpdateException) {
            return [$first, $violation];
        }

        $revised = new WrittenText($second->text, $second->language, $first->tokens + $second->tokens);

        return [$revised, $rules->violation($revised->text, $revised->language)];
    }

    private function propose(int $productId, ProductChange $change, string $text): ItemOutcome
    {
        return ItemOutcome::proposed([$this->currentChange($productId, $change, $text)], $change->storeId);
    }

    private function currentChange(int $productId, ProductChange $change, string $text): FieldChange
    {
        $attribute = (string)$change->textGeneration?->attribute;
        $current = $this->catalog->attributeValues($productId, [$attribute], $change->storeId)[$attribute];

        return new FieldChange($attribute, $current, $text);
    }

    private function save(int $productId, ProductChange $change, string $text): ItemOutcome
    {
        $plan = $this->planner->plan($productId, $change, [(string)$change->textGeneration?->attribute => $text]);
        if ($plan->isSkipped()) {
            return ItemOutcome::skipped($plan->skipReason);
        }

        $changes = $this->storeValueClearer->withInheritance($productId, $change, $plan->changes);
        $cleared = $this->storeValueClearer->clear($productId, $change, $plan);
        $this->catalog->writeAttributes($productId, $plan->attributeWrites, $change->storeId);

        return ItemOutcome::applied(
            array_merge($changes, $this->storeValueClearer->changes($cleared)),
            $change->storeId,
            $this->storeValueClearer->message($cleared)
        );
    }
}
