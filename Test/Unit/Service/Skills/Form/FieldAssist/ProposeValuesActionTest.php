<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Form\FieldAssist;

use MagoAssistant\Mago\Model\Form\PageContext;
use MagoAssistant\Mago\Service\Acl\ToolAccess;
use MagoAssistant\Mago\Service\Form\BlockedFormFields;
use MagoAssistant\Mago\Service\Form\PageAccess;
use MagoAssistant\Mago\Service\Form\PageContextHolder;
use MagoAssistant\Mago\Service\Inline\InlineRequestNormalizer;
use MagoAssistant\Mago\Service\Inline\InlineTurn;
use MagoAssistant\Mago\Service\Privacy\ConversationVault;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;
use MagoAssistant\Mago\Service\Skills\Configuration\BlockedConfigPaths;
use MagoAssistant\Mago\Service\Skills\Form\FieldAssist\ProposedChangeValidator;
use MagoAssistant\Mago\Service\Skills\Form\FieldAssist\ProposeValuesAction;
use MagoAssistant\Mago\Service\Skills\Form\FieldAssist\RuleTreeProposal;
use MagoAssistant\Mago\Service\Tool\ToolCallGate;
use MagoAssistant\Mago\Service\Tool\ToolRegistry;
use MagoAssistant\Mago\Service\Url\AdminPath;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAclAuthorization;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAdminRouteAcl;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAuthorization;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeBackendUrl;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeDesignConfigMetadata;
use MagoAssistant\Mago\Test\Unit\Fakes\FakePermissionChecker;
use MagoAssistant\Mago\Test\Unit\Service\Inline\InlineRequestNormalizerTest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ProposeValuesActionTest extends TestCase
{
    private const PRODUCTS = 'Magento_Catalog::products';
    private const ROUTE = '/admin/catalog/product/edit/id/1/key/abc/';

    #[Test]
    public function itHandsTheBrowserAPreviewOfTheProposedValue(): void
    {
        $result = $this->action()->execute($this->propose(['product.price' => '22.99'], '19.99 plus 15%'), 1);

        $directive = $result['client_directive'];
        self::assertSame('inline_proposal', $directive['type']);
        self::assertSame('product.price', $directive['focused_path']);
        self::assertSame('19.99 plus 15%', $directive['note']);
        self::assertSame(
            ['path' => 'product.price', 'label' => 'Price', 'type' => 'input', 'previous_value' => '19.99', 'value' => '22.99', 'clear_use_default' => false],
            $directive['changes'][0]
        );
        self::assertSame(['namespace' => 'product_form', 'entity_type' => 'product', 'entity_id' => '1', 'store_id' => '', 'is_new' => false], $directive['target']);
    }

    #[Test]
    public function itTellsTheModelOnlyThatTheProposalIsShown(): void
    {
        $result = $this->action()->execute($this->propose(['product.price' => '22.99']), 1);

        self::assertTrue($result['proposed']);
        self::assertSame(1, $result['field_count']);
    }

    #[Test]
    public function itRepeatsTheProposalToTheModelSoAFollowUpCanRefineIt(): void
    {
        $result = $this->action()->execute($this->propose(['product.price' => '22.99']), 1);

        self::assertSame([['path' => 'product.price', 'value' => '22.99', 'characters' => 5]], $result['proposed_changes']);
    }

    #[Test]
    public function itProposesForAStoreViewFieldThatFollowsTheDefaultValue(): void
    {
        $result = $this->action(focusedPath: 'product.meta_title')->execute($this->propose(['product.meta_title' => 'Jacke']), 1);

        self::assertTrue($result['client_directive']['changes'][0]['clear_use_default']);
    }

    #[Test]
    public function itUsesTheFullValueOfTheFocusedFieldAsThePreviousValue(): void
    {
        $full = str_repeat('Lorem ipsum ', 100);

        $result = $this->action(focusedPath: 'product.description', focusedValue: $full)
            ->execute($this->propose(['product.description' => 'Short.']), 1);

        self::assertSame($full, $result['client_directive']['changes'][0]['previous_value']);
    }

    #[Test]
    public function itProposesMoreThanTheFocusedFieldWhenAsked(): void
    {
        $result = $this->action()->execute($this->propose(['product.price' => '22.99', 'product.meta_description' => 'New']), 1);

        self::assertSame(['product.price', 'product.meta_description'], array_column($result['client_directive']['changes'], 'path'));
    }

    #[Test]
    public function itRefusesAValueThatIsNotAnOptionOfTheSelect(): void
    {
        $result = $this->action()->execute($this->propose(['product.visibility' => 'Catalog, Search']), 1);

        self::assertArrayNotHasKey('client_directive', $result);
        self::assertStringContainsString('is not an option of "product.visibility"', $result['error']);
    }

    #[Test]
    public function itAcceptsAnOptionValueOfTheSelect(): void
    {
        $result = $this->action()->execute($this->propose(['product.visibility' => '1']), 1);

        self::assertTrue($result['proposed']);
    }

    #[Test]
    public function itRefusesAMultiselectValueWithAnUnknownOption(): void
    {
        $result = $this->action()->execute($this->propose(['product.category_ids' => '3,99']), 1);

        self::assertStringContainsString('"99" is not an option', $result['error']);
    }

    #[Test]
    public function itRefusesAHiddenField(): void
    {
        $result = $this->action()->execute($this->propose(['product.entity_id' => '9']), 1);

        self::assertStringContainsString('hidden or secret', $result['error']);
    }

    #[Test]
    public function itRefusesADisabledField(): void
    {
        $result = $this->action()->execute($this->propose(['product.sku' => 'NEW']), 1);

        self::assertStringContainsString('disabled', $result['error']);
    }

    #[Test]
    public function itRefusesAFieldThatIsNotOnTheForm(): void
    {
        $result = $this->action()->execute($this->propose(['product.cost' => '5']), 1);

        self::assertStringContainsString('is not a field on this form', $result['error']);
    }

    #[Test]
    public function itRefusesAnInvisibleControlCharacter(): void
    {
        $result = $this->action()->execute($this->propose(['product.meta_description' => "over \u{7f}50"]), 1);

        self::assertStringContainsString('control character', $result['error']);
    }

    #[Test]
    public function itRefusesAPrivacyTokenTheVaultCouldNotResolve(): void
    {
        $result = $this->action()->execute($this->propose(['product.meta_description' => 'For mago://email_3']), 1);

        self::assertStringContainsString('masked for privacy', $result['error']);
    }

    #[Test]
    public function itRefusesAFormTheAdminsRoleMayNotOpen(): void
    {
        $result = $this->action(allowedResources: [])->execute($this->propose(['product.price' => '22.99']), 1);

        self::assertTrue($result['denied']);
        self::assertArrayNotHasKey('client_directive', $result);
    }

    #[Test]
    public function itRefusesAProposalWithoutChanges(): void
    {
        $result = $this->action()->execute(['action' => 'propose_values', 'changes' => []], 1);

        self::assertStringContainsString('changes is required', $result['error']);
    }

    #[Test]
    public function itOnlyWorksDuringAFieldAssistTurn(): void
    {
        $result = $this->action(isInlineTurn: false)->execute($this->propose(['product.price' => '22.99']), 1);

        self::assertStringContainsString('only works in a field assist turn', $result['error']);
    }

    #[Test]
    public function itOnlyProposesConditionsOnACartPriceRuleForm(): void
    {
        $result = $this->action()->execute(['action' => 'propose_values', 'rule_conditions' => ['match' => 'all', 'rules' => []]], 1);

        self::assertSame('Conditions can only be proposed on a cart or catalog price rule form.', $result['error']);
    }

    #[Test]
    public function itDoesNotOfferConditionsOnAnotherForm(): void
    {
        self::assertArrayNotHasKey('rule_conditions', $this->action()->getParameterSchema());
    }

    #[Test]
    public function itRefusesADateThatIsNotWrittenAsYearMonthDay(): void
    {
        $result = $this->action()->execute($this->propose(['product.special_from_date' => '24-12-2026']), 1);

        self::assertStringContainsString('propose the date as YYYY-MM-DD', $result['error']);
    }

    #[Test]
    public function itRefusesADayThatDoesNotExist(): void
    {
        $result = $this->action()->execute($this->propose(['product.special_from_date' => '2026-02-30']), 1);

        self::assertStringContainsString('is not a day that exists', $result['error']);
    }

    #[Test]
    public function itAcceptsADateWrittenAsYearMonthDay(): void
    {
        $result = $this->action()->execute($this->propose(['product.special_from_date' => '2026-12-24']), 1);

        self::assertTrue($result['proposed']);
    }

    #[Test]
    public function itRefusesAProposedValueOverTheCapInsteadOfCuttingIt(): void
    {
        $original = str_repeat('Item. ', 3326) . 'Final clause: honor warranty.';
        $proposal = 'An introduction of forty characters.....' . $original;

        $result = $this->action(focusedPath: 'product.description', focusedValue: $original)
            ->execute($this->propose(['product.description' => $proposal]), 1);

        self::assertArrayNotHasKey('client_directive', $result);
        self::assertStringContainsString(sprintf('has %d characters; field assist takes at most 20000', mb_strlen($proposal)), $result['error']);
    }

    #[Test]
    public function itShowsAProposedValueOfExactlyTheCapWhole(): void
    {
        $proposal = str_repeat('a', InlineRequestNormalizer::FULL_VALUE_CAP);

        $result = $this->action(focusedPath: 'product.description')->execute($this->propose(['product.description' => $proposal]), 1);

        self::assertSame($proposal, $result['client_directive']['changes'][0]['value']);
    }

    #[Test]
    public function itRefusesMoreChangesThanItCanShow(): void
    {
        $changes = array_fill(0, 21, ['path' => 'product.price', 'value' => '22.99']);

        $result = $this->action()->execute(['action' => 'propose_values', 'changes' => $changes], 1);

        self::assertArrayNotHasKey('client_directive', $result);
        self::assertStringContainsString('at most 20 changes, this one has 21', $result['error']);
    }

    #[Test]
    public function itRefusesAChangeWhoseValueIsAList(): void
    {
        $result = $this->action()->execute(['action' => 'propose_values', 'changes' => [
            ['path' => 'product.price', 'value' => '22.99'],
            ['path' => 'product.category_ids', 'value' => ['3', '4']],
        ]], 1);

        self::assertArrayNotHasKey('client_directive', $result);
        self::assertStringContainsString('"product.category_ids" must be a single string', $result['error']);
    }

    #[Test]
    public function itRefusesARichTextFieldEvenWhenAskedOnAnotherField(): void
    {
        $result = $this->action()->execute($this->propose(['product.price' => '22.99', 'product.short_description' => '<p>New</p>']), 1);

        self::assertArrayNotHasKey('client_directive', $result);
        self::assertStringContainsString('"product.short_description" is a rich text field', $result['error']);
    }

    #[Test]
    public function itRefusesAPrivacyTokenTheVaultCouldNotResolveInTheConditions(): void
    {
        $result = $this->action()->execute([
            'action' => 'propose_values',
            'changes' => [['path' => 'product.price', 'value' => '22.99']],
            'rule_conditions' => ['match' => 'all', 'rules' => [['attribute' => 'sku', 'operator' => 'is', 'value' => '[sku_9]']]],
        ], 1);

        self::assertArrayNotHasKey('client_directive', $result);
        self::assertStringContainsString('masked for privacy', $result['error']);
    }

    #[Test]
    public function itRefusesAnInvisibleControlCharacterInTheNote(): void
    {
        $result = $this->action()->execute($this->propose(['product.price' => '22.99'], "plus \u{1b}15%"), 1);

        self::assertStringContainsString('"note" contains an invisible control character', $result['error']);
    }

    #[Test]
    public function itNeverWritesAnything(): void
    {
        self::assertTrue($this->action()->isReadOnly());
    }

    /**
     * @param array<string, string> $values
     * @return array<string, mixed>
     */
    private function propose(array $values, string $note = ''): array
    {
        return [
            'action' => 'propose_values',
            'note' => $note,
            'changes' => array_map(
                static fn (string $path, string $value): array => ['path' => $path, 'value' => $value],
                array_keys($values),
                $values
            ),
        ];
    }

    /**
     * @param string[] $allowedResources
     */
    private function action(
        string $focusedPath = 'product.price',
        ?string $focusedValue = null,
        array $allowedResources = [self::PRODUCTS],
        bool $isInlineTurn = true
    ): ProposeValuesAction {
        $pageContext = $this->pageContext();
        $holder = new PageContextHolder();
        $holder->set($pageContext);
        $inlineTurn = new InlineTurn();
        if ($isInlineTurn) {
            $inlineTurn->start((new InlineRequestNormalizer())->normalize(
                ['path' => $focusedPath, 'value' => $focusedValue],
                $pageContext
            ));
        }
        $vault = new ConversationVault();
        $registry = new ToolRegistry();

        return new ProposeValuesAction(
            $holder,
            new PageAccess(
                new AdminPath(new FakeBackendUrl()),
                new FakeAdminRouteAcl(['catalog/product/edit' => self::PRODUCTS]),
                new FakeAclAuthorization($allowedResources)
            ),
            $inlineTurn,
            new ProposedChangeValidator(
                new BlockedFormFields(new BlockedConfigPaths(), new FakeDesignConfigMetadata()),
                new ToolCallGate($registry, new ToolAccess(new FakeAuthorization(), new FakePermissionChecker())),
                new PrivacyService(new PrivacyFilter($vault, new PiiHeuristic()), $vault, new PiiHeuristic())
            ),
            (new \ReflectionClass(RuleTreeProposal::class))->newInstanceWithoutConstructor()
        );
    }

    private function pageContext(): PageContext
    {
        $fields = InlineRequestNormalizerTest::pageContext()->fields;

        return new PageContext(
            route: self::ROUTE,
            namespace: 'product_form',
            entityType: 'product',
            entityId: '1',
            isNewEntity: false,
            storeId: null,
            fields: $fields,
            fieldCount: count($fields)
        );
    }
}
