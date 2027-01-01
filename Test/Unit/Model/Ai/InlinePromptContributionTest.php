<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Model\Ai;

use MagoAssistant\Mago\Model\Ai\InlinePromptContribution;
use MagoAssistant\Mago\Service\Inline\FocusedField;
use MagoAssistant\Mago\Service\Inline\InlineTurn;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InlinePromptContributionTest extends TestCase
{
    #[Test]
    public function itAddsNothingToAChatTurn(): void
    {
        self::assertSame('', (new InlinePromptContribution(new InlineTurn()))->contribute(4, 1));
    }

    #[Test]
    public function itTellsTheModelWhichFieldTheTurnIsAbout(): void
    {
        $inlineTurn = new InlineTurn();
        $inlineTurn->start(new FocusedField(
            'product.meta_description',
            'Meta Description',
            'textarea',
            'Old text',
            null,
            ['max_text_length' => 255],
            false
        ));

        $prompt = (new InlinePromptContribution($inlineTurn))->contribute(4, 1);

        self::assertStringContainsString('[Field assist]', $prompt);
        self::assertStringContainsString(
            'Focused field: {"path":"product.meta_description","label":"Meta Description","type":"textarea",'
            . '"current_value":"Old text","validation":{"max_text_length":255},"max_length":255}',
            $prompt
        );
    }

    #[Test]
    public function itTellsTheModelWhatBecameOfItsLastProposal(): void
    {
        $inlineTurn = new InlineTurn();
        $inlineTurn->start(new FocusedField('product.name', 'Name', 'input', 'Jacket', null, [], false, false, 'discarded'));

        self::assertStringContainsString(
            'The administrator discarded or undid your last proposal.',
            (new InlinePromptContribution($inlineTurn))->contribute(null, 1)
        );
    }

    #[Test]
    public function itForbidsInventedFacts(): void
    {
        $inlineTurn = new InlineTurn();
        $inlineTurn->start(new FocusedField('product.weight', 'Weight', 'input', '', null, [], false));

        self::assertStringContainsString('Never invent facts', (new InlinePromptContribution($inlineTurn))->contribute(null, 1));
    }
}
