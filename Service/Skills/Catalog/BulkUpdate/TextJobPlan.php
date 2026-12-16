<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Service\Usage\UsageStats;

/**
 * What a "write texts with AI" job will cost and how it stops for the admin: the products that get a
 * text, a token estimate, the budget, the test batch and the failure ratio.
 */
final class TextJobPlan
{
    public const TEST_BATCH = 10;
    public const MAX_FAILURE_RATIO = 0.1;

    /** The instructions, rules and product data of one request, measured on sample products */
    private const INPUT_TOKENS_PER_PRODUCT = 1200;
    private const CHARACTERS_PER_TOKEN = 3;
    private const OUTPUT_OVERHEAD_TOKENS = 40;

    public function __construct(
        public readonly TextRules $rules,
        public readonly int $productsToWrite,
        public readonly int $productsKeepingText,
        public readonly int $tokenBudget,
        public readonly bool $isReviewed
    ) {
    }

    public function estimatedTokens(): int
    {
        return $this->productsToWrite * (self::INPUT_TOKENS_PER_PRODUCT + $this->outputTokensPerProduct());
    }

    public function estimatedCost(): float
    {
        return UsageStats::estimateCost(
            $this->productsToWrite * self::INPUT_TOKENS_PER_PRODUCT,
            $this->productsToWrite * $this->outputTokensPerProduct()
        );
    }

    /**
     * Reviewed texts are all checked by the admin, so they need no test batch
     */
    public function pauseAfterItems(): ?int
    {
        return $this->isReviewed || $this->productsToWrite <= self::TEST_BATCH ? null : self::TEST_BATCH;
    }

    /**
     * @return list<string>
     */
    public function lines(): array
    {
        return array_values(array_filter([
            $this->isReviewed
                ? 'Nothing is saved until you approve it: every text waits for you on the job page.'
                : ($this->pauseAfterItems() === null
                    ? null
                    : sprintf('The first %d texts are saved, then the job pauses so you can check them before it does the rest.', self::TEST_BATCH)),
            sprintf(
                'Estimated AI cost at Claude Sonnet prices: about $%1$s. Safety limit: the job pauses at %3$s tokens, about $%2$s at those prices.',
                number_format(max(0.01, $this->estimatedCost()), 2),
                number_format(max(0.01, $this->budgetCost()), 2),
                number_format($this->tokenBudget)
            ),
            sprintf(
                $this->productsToWrite === 1 ? 'The AI writes 1 text: %2$s.' : 'The AI writes %1$d texts: %2$s.',
                $this->productsToWrite,
                $this->rules->describe()
            ),
            match ($this->productsKeepingText) {
                0 => null,
                1 => '1 product already has text and keeps it.',
                default => sprintf('%d products already have text and keep it.', $this->productsKeepingText),
            },
            sprintf('A text that breaks these rules is not saved, and the job stops when more than %d%% fail.', (int)(self::MAX_FAILURE_RATIO * 100)),
        ]));
    }

    /**
     * What the budget comes to at the same rates as the estimate
     */
    private function budgetCost(): float
    {
        return self::costOf($this->tokenBudget, $this->rules->maxLength);
    }

    /**
     * Tokens in dollars at the mix of one text request (its prompt and a text of at most this many
     * characters), the rate the card estimates with, so the job page speaks the same money
     */
    public static function costOf(int $tokens, int $maxLength): float
    {
        $outputPerProduct = intdiv($maxLength, self::CHARACTERS_PER_TOKEN) + self::OUTPUT_OVERHEAD_TOKENS;
        $perProduct = self::INPUT_TOKENS_PER_PRODUCT + $outputPerProduct;

        return UsageStats::estimateCost(self::INPUT_TOKENS_PER_PRODUCT, $outputPerProduct) / $perProduct * $tokens;
    }

    private function outputTokensPerProduct(): int
    {
        return intdiv($this->rules->maxLength, self::CHARACTERS_PER_TOKEN) + self::OUTPUT_OVERHEAD_TOKENS;
    }
}
