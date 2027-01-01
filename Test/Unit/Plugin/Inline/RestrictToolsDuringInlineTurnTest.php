<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Plugin\Inline;

use MagoAssistant\Mago\Plugin\Inline\RestrictToolsDuringInlineTurn;
use MagoAssistant\Mago\Service\Inline\FocusedField;
use MagoAssistant\Mago\Service\Inline\InlineToolSet;
use MagoAssistant\Mago\Service\Inline\InlineTurn;
use MagoAssistant\Mago\Service\Skills\Form\FieldAssist;
use MagoAssistant\Mago\Service\Tool\ToolRegistry;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAction;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAuthorization;
use MagoAssistant\Mago\Test\Unit\Fakes\FakePermissionChecker;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeSkill;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RestrictToolsDuringInlineTurnTest extends TestCase
{
    private const ALLOWED = ['page_form', 'docs_search', 'cms_data'];

    #[Test]
    public function itLeavesAChatTurnAlone(): void
    {
        [$plugin, $registry] = $this->build(isInlineTurn: false);

        $definitions = $plugin->afterGetToolDefinitions($registry, $registry->getToolDefinitions(1), 1);

        self::assertSame(['page_form', 'docs_search', 'sales_data', 'cms_data'], array_column($definitions, 'name'));
        self::assertNull($plugin->afterGetTool($registry, null, FieldAssist::NAME, 1));
    }

    #[Test]
    public function itOffersOnlyTheInlineToolsAndFieldAssist(): void
    {
        [$plugin, $registry] = $this->build();

        $definitions = $plugin->afterGetToolDefinitions($registry, $registry->getToolDefinitions(1), 1);

        self::assertSame(['page_form', 'docs_search', FieldAssist::NAME], array_column($definitions, 'name'));
    }

    #[Test]
    public function itCutsAMixedToolDownToItsReadActions(): void
    {
        [$plugin, $registry] = $this->build();

        $definitions = $plugin->afterGetToolDefinitions($registry, $registry->getToolDefinitions(1), 1);

        self::assertSame(['describe_form'], $definitions[0]['parameters']['properties']['action']['enum']);
    }

    #[Test]
    public function itLeavesOutAToolWithoutAnyReadAction(): void
    {
        [$plugin, $registry] = $this->build();

        $names = array_column($plugin->afterGetToolDefinitions($registry, $registry->getToolDefinitions(1), 1), 'name');

        self::assertNotContains('cms_data', $names);
    }

    #[Test]
    public function itDoesNotOfferFieldAssistToAnAdminWhoMayNotWrite(): void
    {
        [$plugin, $registry] = $this->build(canWrite: false);

        $names = array_column($plugin->afterGetToolDefinitions($registry, $registry->getToolDefinitions(1), 1), 'name');

        self::assertNotContains(FieldAssist::NAME, $names);
        self::assertNull($plugin->afterGetTool($registry, null, FieldAssist::NAME, 1));
    }

    #[Test]
    public function itResolvesACallToFieldAssist(): void
    {
        [$plugin, $registry] = $this->build();

        self::assertInstanceOf(FieldAssist::class, $plugin->afterGetTool($registry, null, FieldAssist::NAME, 1));
    }

    #[Test]
    public function itAnswersACallToAToolOutsideTheInlineSetWithNoTool(): void
    {
        [$plugin, $registry] = $this->build();

        self::assertNull($plugin->afterGetTool($registry, $registry->getTool('sales_data', 1), 'sales_data', 1));
    }

    #[Test]
    public function itNarrowsTheEnabledToolsTheGuidanceIsBuiltFrom(): void
    {
        [$plugin, $registry] = $this->build();

        $tools = $plugin->afterGetEnabledTools($registry, $registry->getEnabledTools(1), 1);

        self::assertSame(['page_form', 'docs_search', 'cms_data'], array_keys($tools));
    }

    /**
     * @return array{0: RestrictToolsDuringInlineTurn, 1: ToolRegistry}
     */
    private function build(bool $isInlineTurn = true, bool $canWrite = true): array
    {
        $authorization = new FakeAuthorization();
        $permissions = (new FakePermissionChecker())
            ->withDecision('page_form', 'read', true)
            ->withDecision('page_form', 'write', $canWrite)
            ->withDecision('docs_search', 'read', true)
            ->withDecision('sales_data', 'read', true)
            ->withDecision('cms_data', 'read', true)
            ->withDecision('cms_data', 'write', true);
        $registry = new ToolRegistry($permissions, [
            new FakeSkill('page_form', $authorization, [
                'describe_form' => new FakeAction('describe_form', true),
                'write_fields' => new FakeAction('write_fields', false),
            ]),
            new FakeSkill('docs_search', $authorization, ['search' => new FakeAction('search', true)]),
            new FakeSkill('sales_data', $authorization, ['revenue' => new FakeAction('revenue', true)]),
            new FakeSkill('cms_data', $authorization, ['save_page' => new FakeAction('save_page', false)]),
        ]);
        $inlineTurn = new InlineTurn();
        if ($isInlineTurn) {
            $inlineTurn->start(new FocusedField('product.price', 'Price', 'input', '19.99', null, [], false));
        }
        $toolSet = new InlineToolSet(
            new FieldAssist($authorization, ['propose_values' => new FakeAction('propose_values', true)]),
            self::ALLOWED
        );

        return [new RestrictToolsDuringInlineTurn($inlineTurn, $toolSet), $registry];
    }
}
