<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\AttributeInfo;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\TextGeneration;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\TextJobPlan;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\TextRules;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TextJobPlanTest extends TestCase
{
    #[Test]
    public function itRunsATestBatchOfTenWhenThereAreMoreTextsThanThat(): void
    {
        self::assertSame(10, $this->plan(11, false)->pauseAfterItems());
        self::assertNull($this->plan(10, false)->pauseAfterItems());
    }

    #[Test]
    public function itNeedsNoTestBatchWhenEveryTextIsReviewed(): void
    {
        self::assertNull($this->plan(50, true)->pauseAfterItems());
    }

    #[Test]
    public function itEstimatesTokensAndCostFromTheNumberOfTextsAndTheirLength(): void
    {
        $plan = $this->plan(100, false);

        self::assertSame(100 * (1200 + 53 + 40), $plan->estimatedTokens());
        self::assertSame(0.4995, $plan->estimatedCost());
        self::assertSame('Estimated AI cost at Claude Sonnet prices: about $0.50. Safety limit: the job pauses at 300,000 tokens, about $1.16 at those prices.', $plan->lines()[1]);
    }

    #[Test]
    public function theJobPageSpeaksTheSameMoneyAsTheCard(): void
    {
        self::assertSame('1.16', number_format(TextJobPlan::costOf(300000, $this->plan(1, false)->rules->maxLength), 2));
    }

    private function plan(int $texts, bool $isReviewed): TextJobPlan
    {
        $attribute = new AttributeInfo('meta_description', 'Meta Description', 'textarea', 'varchar', false, false, AttributeInfo::SCOPE_STORE);
        $generation = TextGeneration::fromArray(['attribute' => 'meta_description', 'instructions' => 'Short.']);

        return new TextJobPlan(TextRules::for($attribute, $generation, 'en_US'), $texts, 0, 300000, $isReviewed);
    }
}
