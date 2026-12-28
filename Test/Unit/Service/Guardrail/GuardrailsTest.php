<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Guardrail;

use MagoAssistant\Mago\Api\Guardrail\ActionContext;
use MagoAssistant\Mago\Service\Guardrail\Guardrails;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeGuardrail;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLogger;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class GuardrailsTest extends TestCase
{
    #[Test]
    public function withoutGuardrailsEveryWriteIsAllowed(): void
    {
        self::assertNull((new Guardrails())->denialReason($this->context()));
    }

    #[Test]
    public function aDenialWinsWhateverTheOrderOfRegistration(): void
    {
        $allow = FakeGuardrail::allowing();
        $deny = FakeGuardrail::denying('Your role may create discounts up to 30%.');

        self::assertSame(
            'Your role may create discounts up to 30%.',
            (new Guardrails(['first' => $allow, 'second' => $deny]))->denialReason($this->context())
        );
        self::assertSame(
            'Your role may create discounts up to 30%.',
            (new Guardrails(['first' => $deny, 'second' => $allow]))->denialReason($this->context())
        );
        self::assertCount(2, $allow->asked, 'Every guardrail is asked, also after a denial');
    }

    #[Test]
    public function aGuardrailThatThrowsBlocksTheWriteAndIsLogged(): void
    {
        $logger = new FakeLogger();
        $broken = new FakeGuardrail(static fn () => throw new \RuntimeException('Rule table missing'));

        $reason = (new Guardrails(['broken' => $broken, 'ok' => FakeGuardrail::allowing()], $logger))
            ->denialReason($this->context());

        self::assertStringContainsString('could not be checked, so it was blocked', (string)$reason);
        self::assertStringNotContainsString('Rule table missing', (string)$reason);
        self::assertSame(['Mago guardrail "broken" failed: Rule table missing'], $logger->getMessages());
    }

    #[Test]
    public function eachDistinctReasonIsGivenOnce(): void
    {
        $guardrails = new Guardrails([
            'a' => FakeGuardrail::denying('Not on the German store.'),
            'b' => FakeGuardrail::denying('Not on the German store.'),
            'c' => FakeGuardrail::denying(''),
        ]);

        self::assertSame(
            'Not on the German store. A business rule does not allow this action.',
            $guardrails->denialReason($this->context())
        );
    }

    private function context(): ActionContext
    {
        return new ActionContext(3, 'coupon_manager', 'create_rule', ['discount_amount' => 31], 'proposal');
    }
}
