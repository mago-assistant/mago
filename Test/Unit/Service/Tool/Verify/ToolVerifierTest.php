<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Tool\Verify;

use Magento\Framework\Exception\LocalizedException;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Api\Acl;
use MagoAssistant\Mago\Service\Tool\Verify\AclResourceIndex;
use MagoAssistant\Mago\Service\Tool\Verify\CheckStatus;
use MagoAssistant\Mago\Service\Tool\Verify\ToolCheck;
use MagoAssistant\Mago\Service\Tool\Verify\ToolVerifier;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAclResourceProvider;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAction;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeSkill;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeTool;
use MagoAssistant\Mago\Service\Acl\ToolAccess;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAuthorization;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeOptInTool;
use MagoAssistant\Mago\Test\Unit\Fakes\FakePermissionChecker;
use MagoAssistant\Mago\Service\Manifest\ManifestChecker;
use MagoAssistant\Mago\Service\Manifest\ManifestTool;
use MagoAssistant\Mago\Test\Unit\Fakes\PrivacyFixture;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ToolVerifierTest extends TestCase
{
    private const ACL = 'Magento_Sales::actions_view';
    private const CLASSES = ['valid' => [PiiClass::PUBLIC], 'order_id' => [PiiClass::TOKENISE, 'order']];

    #[Test]
    public function itPassesAToolThatDeclaresEverything(): void
    {
        $checks = $this->verifier()->inspect($this->tool(), ['action' => 'check']);

        self::assertSame([], $this->messagesWith(CheckStatus::Failure, $checks));
        self::assertSame([], $this->messagesWith(CheckStatus::Warning, $checks));
    }

    /**
     * config_reader and config_writer take their resource from the path, which a check without
     * input cannot see (#223)
     */
    #[Test]
    public function itNotesThatACheckWithoutInputMissesTheResourceARealCallNeeds(): void
    {
        $checks = $this->verifier()->inspect($this->tool(), []);

        self::assertStringContainsString(
            'pass the call parameters',
            implode("\n", $this->messagesWith(CheckStatus::Pass, $checks))
        );
        self::assertSame([], $this->messagesWith(CheckStatus::Warning, $checks));
    }

    #[Test]
    public function itFailsANameThatProvidersReject(): void
    {
        $tool = new FakeTool('Vies-Check', ['check'], ['check'], self::ACL);

        $checks = $this->verifier()->inspect($tool->withFieldClassification(self::CLASSES), []);

        self::assertStringContainsString('Vies-Check', $this->messagesWith(CheckStatus::Failure, $checks)[0]);
    }

    #[Test]
    public function itFailsAnEmptyDescription(): void
    {
        $checks = $this->verifier()->inspect($this->tool()->withDescription(' '), ['action' => 'check']);

        self::assertSame(
            ['Description is empty: the model picks tools by their description'],
            $this->messagesWith(CheckStatus::Failure, $checks)
        );
    }

    #[Test]
    public function itFailsASchemaThatIsNotAnObjectSchema(): void
    {
        $checks = $this->verifier()->inspect($this->tool()->withParameterSchema(['properties' => []]), ['action' => 'check']);

        self::assertSame(
            ['Parameter schema must have "type": "object"'],
            $this->messagesWith(CheckStatus::Failure, $checks)
        );
    }

    #[Test]
    public function itFailsWhenTheToolHasNoAclResource(): void
    {
        $tool = (new FakeTool('vies_check', ['check'], ['check'], ''))->withFieldClassification(self::CLASSES);

        $checks = $this->verifier()->inspect($tool, []);

        $failure = $this->messagesWith(CheckStatus::Failure, $checks)[0];
        self::assertStringContainsString('No ACL resource', $failure);
        self::assertStringContainsString('refused for everyone', $failure);
        self::assertStringContainsString('Acl::MAGO_PER_USER', $failure);
    }

    /**
     * A tool that touches no Magento data says so with the per-user sentinel; that is a complete
     * declaration, not a missing one, and acl.xml is not expected to know it.
     */
    #[Test]
    public function itPassesAToolGatedPerUser(): void
    {
        $tool = (new FakeTool('issue_tracker', ['list'], ['list'], Acl::MAGO_PER_USER))
            ->withFieldClassification(self::CLASSES);

        $checks = $this->verifier()->inspect($tool, ['action' => 'list']);

        self::assertSame([], $this->messagesWith(CheckStatus::Failure, $checks));
        self::assertStringContainsString('Gated per user', implode("\n", $this->messagesWith(CheckStatus::Pass, $checks)));
    }

    /**
     * A tool from another module passes and is still offered to nobody until it is switched on;
     * verify says so. A tool of Mago's own gets no such line.
     */
    #[Test]
    public function itSaysThatAToolFromAnotherModuleIsOffUntilSwitchedOn(): void
    {
        $fromAnotherModule = new FakeOptInTool('rma', ['search'], ['search'], self::ACL);

        $passes = implode("\n", $this->messagesWith(
            CheckStatus::Pass,
            $this->verifier()->inspect($fromAnotherModule, ['action' => 'search'])
        ));
        $ownPasses = implode("\n", $this->messagesWith(
            CheckStatus::Pass,
            $this->verifier()->inspect($this->tool(), ['action' => 'check'])
        ));

        self::assertStringContainsString('Off until switched on', $passes);
        self::assertStringContainsString('Skills & Permissions', $passes);
        self::assertStringNotContainsString('Off until switched on', $ownPasses);
    }

    #[Test]
    public function itFailsAnAclResourceNoAclXmlDeclares(): void
    {
        $tool = new FakeTool('vies_check', ['check'], ['check'], 'Magento_Sales::action_view');

        $checks = $this->verifier()->inspect($tool->withFieldClassification(self::CLASSES), []);

        self::assertStringContainsString(
            '"Magento_Sales::action_view" is not declared',
            $this->messagesWith(CheckStatus::Failure, $checks)[0]
        );
    }

    #[Test]
    public function itFailsAReadOnlyToolWhoseCallWrites(): void
    {
        $checks = $this->verifier()->inspect($this->tool(), ['action' => 'cancel']);

        self::assertSame(
            ['isReadOnly() is true but isReadOnlyAction() says this call writes'],
            $this->messagesWith(CheckStatus::Failure, $checks)
        );
    }

    #[Test]
    public function itFailsRulesThatAreNotValidPiiClasses(): void
    {
        $tool = $this->tool()->withFieldClassification([
            'valid' => ['public-ish'],
            'order_id' => [PiiClass::TOKENISE],
        ]);

        $failures = $this->messagesWith(CheckStatus::Failure, $this->verifier()->inspect($tool, ['action' => 'check']));

        self::assertCount(2, $failures);
        self::assertStringContainsString('"valid" needs a PiiClass rule', $failures[0]);
        self::assertStringContainsString('"order_id" tokenises without a token type', $failures[1]);
    }

    #[Test]
    public function itFailsATokenTypeTheTokenMatchersWouldNotRecognise(): void
    {
        $tool = $this->tool()->withFieldClassification(['tax_id' => [PiiClass::TOKENISE, 'tax_id']]);

        $failures = $this->messagesWith(CheckStatus::Failure, $this->verifier()->inspect($tool, ['action' => 'check']));

        self::assertSame(['Field "tax_id" uses token type "tax_id", which is minted as "taxid": use lowercase letters only'], $failures);
    }

    #[Test]
    public function itWarnsWhenTheClassificationIsEmpty(): void
    {
        $checks = $this->verifier()->inspect($this->tool()->withFieldClassification([]), []);

        self::assertSame(
            ['Field classification is empty: the model only ever sees "error"'],
            $this->messagesWith(CheckStatus::Warning, $checks)
        );
    }

    #[Test]
    public function aRunShowsWhatTheModelSeesAndFailsOnUndeclaredFields(): void
    {
        $tool = $this->tool()->withResult(['valid' => true, 'email' => 'jan@example.com']);

        $run = $this->verifier()->run($tool, ['action' => 'check']);

        self::assertSame(['valid' => true, 'email' => 'jan@example.com'], $run->rawResult);
        self::assertSame(['valid' => true], $run->modelView);
        self::assertSame(
            ['Undeclared fields, stripped before the model sees them: email'],
            $this->messagesWith(CheckStatus::Failure, $run->checks)
        );
    }

    #[Test]
    public function aRunPassesWhenEveryFieldIsClassified(): void
    {
        $tool = $this->tool()->withResult(['valid' => true, 'order_id' => '000001234']);

        $run = $this->verifier()->run($tool, ['action' => 'check']);

        self::assertSame(['valid' => true, 'order_id' => 'mago://order_1'], $run->modelView);
        self::assertSame([], $this->messagesWith(CheckStatus::Failure, $run->checks));
    }

    #[Test]
    public function aRunWarnsWhenTheToolReturnsAnError(): void
    {
        $tool = $this->tool()->withResult(['error' => 'VIES is unreachable']);

        $run = $this->verifier()->run($tool, ['action' => 'check']);

        self::assertStringContainsString('Reference: ', $run->modelView['error']);
        self::assertStringNotContainsString('VIES is unreachable', $run->modelView['error']);
        self::assertSame(
            ['The tool returned an error: ' . $run->modelView['error']],
            $this->messagesWith(CheckStatus::Warning, $run->checks)
        );
    }

    #[Test]
    public function aRefusedWriteShowsOnlyTheKnownMessageAndNeverRuns(): void
    {
        $tool = $this->createMock(ManifestTool::class);
        $tool->method('isReadOnlyAction')->willReturn(false);
        $tool->expects(self::once())->method('findRefusal')->willReturn([
            'error_code' => 'missing_store_view',
            'error' => 'DIAGNOSTIC_MARKER',
        ]);
        $tool->expects(self::never())->method('execute');

        $run = $this->verifier()->run($tool, ['action' => 'update']);

        self::assertSame(['error' => 'Choose a store view.', 'error_code' => 'missing_store_view'], $run->modelView);
        self::assertSame(
            ['The tool returned an error: Choose a store view.'],
            $this->messagesWith(CheckStatus::Warning, $run->checks)
        );
    }

    #[Test]
    public function aThrownExceptionIsAlsoReportedByReference(): void
    {
        $tool = $this->createStub(ManifestTool::class);
        $tool->method('execute')->willThrowException(new LocalizedException(__('DIAGNOSTIC_MARKER')));

        $run = $this->verifier()->run($tool, []);

        self::assertStringContainsString('Reference: ', $run->modelView['error']);
        self::assertStringNotContainsString('DIAGNOSTIC_MARKER', (string)json_encode([$run->modelView, $run->checks]));
    }

    #[Test]
    public function aManifestToolAlsoGetsTheChecksOfItsRoutes(): void
    {
        $tool = $this->createStub(ManifestTool::class);
        $tool->method('getName')->willReturn('faq');
        $tool->method('getDescription')->willReturn('FAQ.');
        $tool->method('getParameterSchema')->willReturn(['type' => 'object']);
        $tool->method('getMagentoAcl')->willReturn(self::ACL);
        $tool->method('isReadOnly')->willReturn(true);
        $tool->method('isReadOnlyAction')->willReturn(true);
        $tool->method('getFieldClassification')->willReturn(['faq_id' => [PiiClass::PUBLIC]]);
        $routeCheck = ToolCheck::pass('Action "search": GET /V1/faq/search -> Repo::getList()');
        $checker = $this->createMock(ManifestChecker::class);
        $checker->expects(self::once())->method('check')->with($tool, ['action' => 'search'])->willReturn([$routeCheck]);

        $checks = $this->verifier($checker)->inspect($tool, ['action' => 'search']);

        self::assertSame($routeCheck, end($checks));
        self::assertSame([], array_filter($checks, static fn (ToolCheck $c) => $c->isFailure()));
    }

    #[Test]
    public function aVerifierWithoutTheCheckerLeavesAManifestToolToTheGenericChecks(): void
    {
        $tool = $this->createStub(ManifestTool::class);
        $tool->method('getName')->willReturn('faq');
        $tool->method('getDescription')->willReturn('FAQ.');
        $tool->method('getParameterSchema')->willReturn(['type' => 'object']);
        $tool->method('getMagentoAcl')->willReturn(self::ACL);
        $tool->method('isReadOnly')->willReturn(true);
        $tool->method('isReadOnlyAction')->willReturn(true);
        $tool->method('getFieldClassification')->willReturn(['faq_id' => [PiiClass::PUBLIC]]);

        $messages = array_map(static fn (ToolCheck $c) => $c->message, $this->verifier()->inspect($tool, []));

        self::assertSame([], preg_grep('/^Action /', $messages));
    }

    /**
     * OpenAI rejects the whole tool for a boolean "required" on a property
     */
    #[Test]
    public function itFailsARequiredFlagOnAProperty(): void
    {
        $tool = $this->tool()->withParameterSchema([
            'type' => 'object',
            'properties' => [
                'vat_number' => ['type' => 'string', 'required' => true],
                'lines' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['sku' => ['type' => 'string', 'required' => true]],
                    'required' => ['sku'],
                ]],
            ],
            'required' => ['vat_number'],
        ]);

        $failures = $this->messagesWith(CheckStatus::Failure, $this->verifier()->inspect($tool, ['action' => 'check']));

        self::assertCount(1, $failures);
        self::assertStringContainsString('vat_number, lines[].sku', $failures[0]);
    }

    /**
     * A skill's combined schema keeps the first declaration of a shared parameter; the flag of a later
     * action still reaches the provider when that action is offered on its own.
     */
    #[Test]
    public function itFindsARequiredFlagThatTheCombinedSkillSchemaHides(): void
    {
        $skill = new FakeSkill('cms_fake', new FakeAuthorization(), [
            'get' => new FakeAction('get', true, ['identifier' => ['type' => 'string']]),
            'create' => new FakeAction('create', false, ['identifier' => ['type' => 'string', 'required' => true]]),
        ]);

        $failures = $this->messagesWith(CheckStatus::Failure, $this->verifier()->inspect($skill, ['action' => 'get']));

        self::assertStringContainsString('identifier (action create)', implode("\n", $failures));
    }

    #[Test]
    public function noBuiltInActionDeclaresARequiredFlag(): void
    {
        $offenders = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../../../../Service'));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php'
                && preg_match("/'required'\\s*=>\\s*(true|false)\\b/", (string)file_get_contents($file->getPathname()))
            ) {
                $offenders[] = $file->getFilename();
            }
        }

        self::assertSame([], $offenders);
    }

    private function verifier(?ManifestChecker $manifestChecker = null): ToolVerifier
    {
        return new ToolVerifier(
            PrivacyFixture::filter(),
            new AclResourceIndex(FakeAclResourceProvider::withResources(self::ACL)),
            new ToolAccess(new FakeAuthorization(), new FakePermissionChecker()),
            $manifestChecker
        );
    }

    private function tool(): FakeTool
    {
        return (new FakeTool('vies_check', ['check'], ['check'], self::ACL))->withFieldClassification(self::CLASSES);
    }

    /**
     * @param ToolCheck[] $checks
     * @return string[]
     */
    private function messagesWith(CheckStatus $status, array $checks): array
    {
        return array_values(array_map(
            static fn (ToolCheck $check) => $check->message,
            array_filter($checks, static fn (ToolCheck $check) => $check->status === $status)
        ));
    }
}
