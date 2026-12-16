<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Plugin\Inline;

use MagoAssistant\Mago\Plugin\Inline\SkipAnswerWidgetsDuringInlineTurn;
use MagoAssistant\Mago\Service\Inline\FocusedField;
use MagoAssistant\Mago\Service\Inline\InlineTurn;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConfigRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SkipAnswerWidgetsDuringInlineTurnTest extends TestCase
{
    #[Test]
    public function itLeavesTheWidgetGuideOutOfAFieldAssistTurn(): void
    {
        $inlineTurn = new InlineTurn();
        $inlineTurn->start(new FocusedField('product.price', 'Price', 'input', '19.99', null, [], false));

        self::assertFalse((new SkipAnswerWidgetsDuringInlineTurn($inlineTurn))->afterIsAnswerWidgetsEnabled(new FakeConfigRepository(), true));
    }

    #[Test]
    public function itKeepsTheWidgetGuideInTheChat(): void
    {
        self::assertTrue((new SkipAnswerWidgetsDuringInlineTurn(new InlineTurn()))->afterIsAnswerWidgetsEnabled(new FakeConfigRepository(), true));
    }

    #[Test]
    public function itKeepsWidgetsOffWhenTheStoreTurnedThemOff(): void
    {
        self::assertFalse((new SkipAnswerWidgetsDuringInlineTurn(new InlineTurn()))->afterIsAnswerWidgetsEnabled(new FakeConfigRepository(), false));
    }
}
