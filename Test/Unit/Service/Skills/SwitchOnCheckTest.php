<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills;

use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Service\Acl\ToolAccess;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Privacy\ConversationVault;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;
use MagoAssistant\Mago\Service\Skills\SwitchOnCheck;
use MagoAssistant\Mago\Service\Tool\Verify\AclResourceIndex;
use MagoAssistant\Mago\Service\Tool\Verify\ToolCheck;
use MagoAssistant\Mago\Service\Tool\Verify\ToolVerifier;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAclResourceProvider;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAuthorization;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLogger;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeOptInTool;
use MagoAssistant\Mago\Test\Unit\Fakes\FakePermissionChecker;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What stands between a tool from another module and being switched on is what mago:tool:verify
 * says about it, so the check is run through the real verifier here.
 */
final class SwitchOnCheckTest extends TestCase
{
    private const DECLARED_ACL = 'Vendor_Returns::rma';

    private FakeLogger $log;

    protected function setUp(): void
    {
        $this->log = new FakeLogger();
    }

    #[Test]
    public function aToolThatPassesVerifyHasNothingAgainstIt(): void
    {
        $tool = new FakeOptInTool('rma', ['search'], ['search'], self::DECLARED_ACL);

        self::assertSame(['failures' => [], 'warnings' => []], $this->check($this->verifier())->of($tool));
    }

    /**
     * The same fault verify reports on the command line: a resource no acl.xml declares.
     */
    #[Test]
    public function whatVerifyFailsIsReportedAsAFailure(): void
    {
        $tool = new FakeOptInTool('rma', ['search'], ['search'], 'Vendor_Returns::nowhere');

        $found = $this->check($this->verifier())->of($tool);

        self::assertNotSame([], $found['failures']);
        self::assertStringContainsString('Vendor_Returns::nowhere', implode("\n", $found['failures']));
        self::assertStringContainsString('not declared in any acl.xml', implode("\n", $found['failures']));
    }

    #[Test]
    public function failuresAndWarningsAreKeptApartAndPassesLeftOut(): void
    {
        $verifier = $this->createStub(ToolVerifier::class);
        $verifier->method('inspect')->willReturn([
            ToolCheck::pass('fine'),
            ToolCheck::warning('a public catch-all'),
            ToolCheck::failure('no such route'),
            ToolCheck::warning('writes to an anonymous route'),
        ]);

        self::assertSame(
            ['failures' => ['no such route'], 'warnings' => ['a public catch-all', 'writes to an anonymous route']],
            $this->check($verifier)->of(new FakeOptInTool('rma', ['search'], ['search']))
        );
    }

    /**
     * A check that breaks is not a pass: the tool stays off, and what broke is in the log under the
     * reference the admin is shown.
     */
    #[Test]
    public function aCheckThatCannotBeMadeCountsAsAFailure(): void
    {
        $verifier = $this->createStub(ToolVerifier::class);
        $verifier->method('inspect')->willThrowException(new \RuntimeException('route table unreadable'));

        $found = $this->check($verifier)->of(new FakeOptInTool('rma', ['search'], ['search']));

        self::assertCount(1, $found['failures']);
        self::assertMatchesRegularExpression(
            '/^The skill could not be checked\. Reference: [0-9a-f]{8}$/',
            $found['failures'][0]
        );
        self::assertStringNotContainsString('route table unreadable', $found['failures'][0]);
        self::assertSame([], $found['warnings']);
    }

    private function check(ToolVerifier $verifier): SwitchOnCheck
    {
        return new SwitchOnCheck(
            $verifier,
            new ErrorReporter(new ErrorLogger($this->log, new Json()), new PiiHeuristic())
        );
    }

    private function verifier(): ToolVerifier
    {
        return new ToolVerifier(
            new PrivacyFilter(new ConversationVault(), new PiiHeuristic()),
            new AclResourceIndex(FakeAclResourceProvider::withResources(self::DECLARED_ACL)),
            new ToolAccess(new FakeAuthorization(), new FakePermissionChecker())
        );
    }
}
