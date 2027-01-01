<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Plugin\Inline;

use MagoAssistant\Mago\Plugin\Inline\RefuseWritesDuringInlineTurn;
use MagoAssistant\Mago\Service\Acl\ToolAccess;
use MagoAssistant\Mago\Service\Inline\FocusedField;
use MagoAssistant\Mago\Service\Inline\InlineTurn;
use MagoAssistant\Mago\Service\Tool\ToolCallGate;
use MagoAssistant\Mago\Service\Tool\ToolRegistry;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAction;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAuthorization;
use MagoAssistant\Mago\Test\Unit\Fakes\FakePermissionChecker;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeSkill;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RefuseWritesDuringInlineTurnTest extends TestCase
{
    #[Test]
    public function itRefusesAWriteDuringAFieldAssistTurn(): void
    {
        $reason = $this->plugin(true)->afterDenialReason($this->gate(), null, $this->pageForm(), ['action' => 'write_fields'], 1);

        self::assertStringContainsString('field_assist propose_values', (string)$reason);
    }

    #[Test]
    public function itLetsAReadThrough(): void
    {
        self::assertNull($this->plugin(true)->afterDenialReason($this->gate(), null, $this->pageForm(), ['action' => 'describe_form'], 1));
    }

    #[Test]
    public function itLeavesAWriteInTheChatAlone(): void
    {
        self::assertNull($this->plugin(false)->afterDenialReason($this->gate(), null, $this->pageForm(), ['action' => 'write_fields'], 1));
    }

    #[Test]
    public function itKeepsAnEarlierDenial(): void
    {
        $reason = $this->plugin(true)->afterDenialReason($this->gate(), 'Access denied', $this->pageForm(), ['action' => 'write_fields'], 1);

        self::assertSame('Access denied', $reason);
    }

    private function plugin(bool $isInlineTurn): RefuseWritesDuringInlineTurn
    {
        $inlineTurn = new InlineTurn();
        if ($isInlineTurn) {
            $inlineTurn->start(new FocusedField('product.price', 'Price', 'input', '19.99', null, [], false));
        }

        return new RefuseWritesDuringInlineTurn($inlineTurn);
    }

    private function pageForm(): FakeSkill
    {
        return new FakeSkill('page_form', new FakeAuthorization(), [
            'describe_form' => new FakeAction('describe_form', true),
            'write_fields' => new FakeAction('write_fields', false),
        ]);
    }

    private function gate(): ToolCallGate
    {
        return new ToolCallGate(new ToolRegistry(), new ToolAccess(new FakeAuthorization(), new FakePermissionChecker()));
    }
}
