<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Plugin\Inline;

use MagoAssistant\Mago\Plugin\Inline\UseInlineAiService;
use MagoAssistant\Mago\Service\Inline\FocusedField;
use MagoAssistant\Mago\Service\Inline\InlineAssistConfig;
use MagoAssistant\Mago\Service\Inline\InlineTurn;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConfigRepository;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeScopeConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class UseInlineAiServiceTest extends TestCase
{
    #[Test]
    public function itRunsAFieldAssistTurnOnTheFieldAssistService(): void
    {
        self::assertSame('haiku', $this->plugin(true, 'haiku')->afterGetAiServiceId(new FakeConfigRepository(), 'opus'));
    }

    #[Test]
    public function itKeepsTheChatServiceWhenFieldAssistHasNoneOfItsOwn(): void
    {
        self::assertSame('opus', $this->plugin(true, '')->afterGetAiServiceId(new FakeConfigRepository(), 'opus'));
    }

    #[Test]
    public function itKeepsTheChatServiceOutsideAFieldAssistTurn(): void
    {
        self::assertSame('opus', $this->plugin(false, 'haiku')->afterGetAiServiceId(new FakeConfigRepository(), 'opus'));
    }

    private function plugin(bool $isInlineTurn, string $inlineServiceId): UseInlineAiService
    {
        $inlineTurn = new InlineTurn();
        if ($isInlineTurn) {
            $inlineTurn->start(new FocusedField('product.price', 'Price', 'input', '19.99', null, [], false));
        }

        return new UseInlineAiService(
            $inlineTurn,
            new InlineAssistConfig(new FakeScopeConfig([InlineAssistConfig::XML_PATH_AI_SERVICE => $inlineServiceId]))
        );
    }
}
