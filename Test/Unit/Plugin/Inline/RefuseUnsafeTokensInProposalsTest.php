<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Plugin\Inline;

use MagoAssistant\Mago\Plugin\Inline\RefuseUnsafeTokensInProposals;
use MagoAssistant\Mago\Service\Acl\ToolAccess;
use MagoAssistant\Mago\Service\Privacy\ConversationVault;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;
use MagoAssistant\Mago\Service\Skills\Form\FieldAssist;
use MagoAssistant\Mago\Service\Tool\ToolCallGate;
use MagoAssistant\Mago\Service\Tool\ToolRegistry;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAction;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAuthorization;
use MagoAssistant\Mago\Test\Unit\Fakes\FakePermissionChecker;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeSkill;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RefuseUnsafeTokensInProposalsTest extends TestCase
{
    #[Test]
    public function itRefusesAProposalCarryingAnAdminUrlToken(): void
    {
        $reason = $this->plugin()->afterDenialReason($this->gate(), null, $this->fieldAssist(), $this->propose('See mago://url_1'), 1);

        self::assertStringContainsString('admin URL', (string)$reason);
    }

    #[Test]
    public function itRefusesAProposalCarryingTextACustomerWrote(): void
    {
        $reason = $this->plugin()->afterDenialReason($this->gate(), null, $this->fieldAssist(), $this->propose('Customers say [reviewtext_2]'), 1);

        self::assertStringContainsString('text a customer wrote', (string)$reason);
    }

    #[Test]
    public function itLetsAPlainProposalThrough(): void
    {
        self::assertNull($this->plugin()->afterDenialReason($this->gate(), null, $this->fieldAssist(), $this->propose('A warm jacket'), 1));
    }

    #[Test]
    public function itLeavesOtherToolsAlone(): void
    {
        $tool = new FakeSkill('product_data', new FakeAuthorization(), ['lookup' => new FakeAction('lookup', true)]);

        self::assertNull($this->plugin()->afterDenialReason($this->gate(), null, $tool, ['action' => 'lookup', 'note' => 'mago://url_1'], 1));
    }

    #[Test]
    public function itKeepsAnEarlierDenial(): void
    {
        $reason = $this->plugin()->afterDenialReason($this->gate(), 'Access denied', $this->fieldAssist(), $this->propose('mago://url_1'), 1);

        self::assertSame('Access denied', $reason);
    }

    /**
     * @return array<string, mixed>
     */
    private function propose(string $value): array
    {
        return ['action' => 'propose_values', 'changes' => [['path' => 'data.product.description', 'value' => $value]]];
    }

    private function plugin(): RefuseUnsafeTokensInProposals
    {
        $vault = new ConversationVault();

        return new RefuseUnsafeTokensInProposals(
            new PrivacyService(new PrivacyFilter($vault, new PiiHeuristic()), $vault, new PiiHeuristic())
        );
    }

    private function fieldAssist(): FieldAssist
    {
        return new FieldAssist(new FakeAuthorization(), ['propose_values' => new FakeAction('propose_values', true)]);
    }

    private function gate(): ToolCallGate
    {
        return new ToolCallGate(new ToolRegistry(), new ToolAccess(new FakeAuthorization(), new FakePermissionChecker()));
    }
}
