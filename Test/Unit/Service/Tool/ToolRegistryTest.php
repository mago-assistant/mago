<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Tool;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\Acl;
use MagoAssistant\Mago\Api\Tool\ToolProviderInterface;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Service\Skills\PermissionChecker;
use MagoAssistant\Mago\Service\Tool\ToolRegistry;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAction;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAuthorization;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAvailabilityAwareTool;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLogger;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeOptInTool;
use MagoAssistant\Mago\Test\Unit\Fakes\FakePermissionChecker;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeSkill;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeTool;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ToolRegistryTest extends TestCase
{
    private const ADMIN_ID = 7;

    private FakeSkill $cmsData;
    private FakeTool $cacheManager;

    protected function setUp(): void
    {
        $authorization = $this->createMock(AuthorizationInterface::class);
        $this->cmsData = new FakeSkill('cms_data', $authorization, [
            'list_pages' => new FakeAction('list_pages', true, ['limit' => ['type' => 'integer']]),
            'update_page' => new FakeAction('update_page', false, [
                'limit' => ['type' => 'integer'],
                'content' => ['type' => 'string'],
            ]),
        ]);
        $this->cacheManager = new FakeTool('cache_manager', ['status', 'flush'], ['status']);
    }

    #[Test]
    public function readGrantNarrowsDescriptionEnumAndParamsOfActionScopedTool(): void
    {
        $registry = $this->registry(['cms_data' => 'read']);

        $definition = $registry->getToolDefinition($this->cmsData, self::ADMIN_ID);

        self::assertSame('Fake cms_data. Actions: "list_pages" (list_pages description).', $definition['description']);
        self::assertSame(['list_pages'], $definition['parameters']['properties']['action']['enum']);
        self::assertArrayHasKey('limit', $definition['parameters']['properties']);
        self::assertArrayNotHasKey('content', $definition['parameters']['properties']);
    }

    #[Test]
    public function writeGrantAdvertisesTheFullTool(): void
    {
        $registry = $this->registry(['cms_data' => 'write']);

        $definition = $registry->getToolDefinition($this->cmsData, self::ADMIN_ID);

        self::assertStringContainsString('"update_page"', $definition['description']);
        self::assertSame(['list_pages', 'update_page'], $definition['parameters']['properties']['action']['enum']);
        self::assertArrayHasKey('content', $definition['parameters']['properties']);
    }

    #[Test]
    public function readGrantOnlyFiltersTheEnumOfAToolThatIsNotActionScoped(): void
    {
        $registry = $this->registry(['cache_manager' => 'read']);

        $definition = $registry->getToolDefinition($this->cacheManager, self::ADMIN_ID);

        self::assertSame(['status'], $definition['parameters']['properties']['action']['enum']);
        self::assertSame($this->cacheManager->getDescription(), $definition['description']);
    }

    #[Test]
    public function toolDefinitionsOnlyContainToolsTheUserMayInvoke(): void
    {
        $registry = $this->registry(['cms_data' => 'read', 'cache_manager' => 'disabled']);

        $definitions = $registry->getToolDefinitions(self::ADMIN_ID);

        self::assertSame(['cms_data'], array_column($definitions, 'name'));
    }

    #[Test]
    public function writeAccessFollowsTheGrant(): void
    {
        $registry = $this->registry(['cms_data' => 'read', 'cache_manager' => 'write']);

        self::assertFalse($registry->hasWriteAccess($this->cmsData, self::ADMIN_ID));
        self::assertTrue($registry->hasWriteAccess($this->cacheManager, self::ADMIN_ID));
    }

    #[Test]
    public function parameterSchemaIsBuiltOncePerToolPerRequest(): void
    {
        $registry = $this->registry(['cms_data' => 'read', 'cache_manager' => 'read']);

        $registry->getToolDefinitions(self::ADMIN_ID);
        $registry->getEnabledTools(self::ADMIN_ID);
        $registry->getTool('cache_manager', self::ADMIN_ID);
        $registry->getToolDefinition($this->cacheManager, self::ADMIN_ID);

        self::assertSame(1, $this->cacheManager->getSchemaCalls());
    }

    #[Test]
    public function withoutPermissionCheckerEverythingIsAdvertisedUnfiltered(): void
    {
        $registry = new ToolRegistry(null, [$this->cmsData, $this->cacheManager]);

        $definitions = $registry->getToolDefinitions(self::ADMIN_ID);

        self::assertCount(2, $definitions);
        self::assertSame(['list_pages', 'update_page'], $definitions[0]['parameters']['properties']['action']['enum']);
        self::assertTrue($registry->hasWriteAccess($this->cmsData, self::ADMIN_ID));
    }

    /**
     * @param array<string, string> $grants skill name => read|write|disabled
     */
    private function registry(array $grants): ToolRegistry
    {
        $checker = $this->createMock(PermissionChecker::class);
        $checker->method('isAllowed')->willReturnCallback(
            static function (int $adminUserId, string $skill, string $action) use ($grants): bool {
                if ($adminUserId !== self::ADMIN_ID) {
                    return false;
                }
                return match ($grants[$skill] ?? 'disabled') {
                    'write' => true,
                    'read' => $action === 'read',
                    default => false,
                };
            }
        );

        return new ToolRegistry($checker, [$this->cmsData, $this->cacheManager]);
    }

    private const ADMIN_USER_ID = 42;

    private function readOnlySkill(): FakeSkill
    {
        return new FakeSkill('read_only_skill', new FakeAuthorization(), [
            'view' => new FakeAction('view', true),
        ]);
    }

    private function writeOnlySkill(): FakeSkill
    {
        return new FakeSkill('write_only_skill', new FakeAuthorization(), [
            'do' => new FakeAction('do', false),
        ]);
    }

    private function mixedSkill(): FakeSkill
    {
        return new FakeSkill('mixed_skill', new FakeAuthorization(), [
            'view' => new FakeAction('view', true),
            'do' => new FakeAction('do', false),
        ]);
    }

    #[Test]
    public function itHidesAReadOnlyToolWhenTheGrantIsDisabled(): void
    {
        $tool = $this->readOnlySkill();
        $permissionChecker = (new FakePermissionChecker())->withDecision('read_only_skill', 'read', false);
        $registry = new ToolRegistry($permissionChecker, [$tool]);

        self::assertSame([], $registry->getEnabledTools(self::ADMIN_USER_ID));
        self::assertNull($registry->getTool('read_only_skill', self::ADMIN_USER_ID));
    }

    #[Test]
    public function itShowsAReadOnlyToolWithOnlyAReadGrant(): void
    {
        $tool = $this->readOnlySkill();
        $permissionChecker = (new FakePermissionChecker())->withDecision('read_only_skill', 'read', true);
        $registry = new ToolRegistry($permissionChecker, [$tool]);

        self::assertSame(['read_only_skill' => $tool], $registry->getEnabledTools(self::ADMIN_USER_ID));
        self::assertSame($tool, $registry->getTool('read_only_skill', self::ADMIN_USER_ID));
    }

    #[Test]
    public function itHidesAWriteOnlyToolWhenTheUserOnlyHasReadGrant(): void
    {
        $tool = $this->writeOnlySkill();
        $permissionChecker = (new FakePermissionChecker())
            ->withDecision('write_only_skill', 'read', true)
            ->withDecision('write_only_skill', 'write', false);
        $registry = new ToolRegistry($permissionChecker, [$tool]);

        self::assertSame([], $registry->getEnabledTools(self::ADMIN_USER_ID));
    }

    #[Test]
    public function itShowsAWriteOnlyToolOnlyWithAWriteGrant(): void
    {
        $tool = $this->writeOnlySkill();
        $permissionChecker = (new FakePermissionChecker())->withDecision('write_only_skill', 'write', true);
        $registry = new ToolRegistry($permissionChecker, [$tool]);

        self::assertSame(['write_only_skill' => $tool], $registry->getEnabledTools(self::ADMIN_USER_ID));
    }

    #[Test]
    public function itShowsAMixedToolWithOnlyAReadGrant(): void
    {
        $tool = $this->mixedSkill();
        $permissionChecker = (new FakePermissionChecker())->withDecision('mixed_skill', 'read', true);
        $registry = new ToolRegistry($permissionChecker, [$tool]);

        self::assertSame(['mixed_skill' => $tool], $registry->getEnabledTools(self::ADMIN_USER_ID));
    }

    #[Test]
    public function itFiltersTheActionEnumOfAMixedToolToReadActionsWithoutWriteGrant(): void
    {
        $tool = $this->mixedSkill();
        $permissionChecker = (new FakePermissionChecker())
            ->withDecision('mixed_skill', 'read', true)
            ->withDecision('mixed_skill', 'write', false);
        $registry = new ToolRegistry($permissionChecker, [$tool]);

        $definitions = $registry->getToolDefinitions(self::ADMIN_USER_ID);

        self::assertSame(['view'], $definitions[0]['parameters']['properties']['action']['enum']);
    }

    #[Test]
    public function itKeepsTheFullActionEnumOfAMixedToolWithAWriteGrant(): void
    {
        $tool = $this->mixedSkill();
        $permissionChecker = (new FakePermissionChecker())
            ->withDecision('mixed_skill', 'read', true)
            ->withDecision('mixed_skill', 'write', true);
        $registry = new ToolRegistry($permissionChecker, [$tool]);

        $definitions = $registry->getToolDefinitions(self::ADMIN_USER_ID);

        self::assertSame(['view', 'do'], $definitions[0]['parameters']['properties']['action']['enum']);
    }

    #[Test]
    public function itAllowsAReadActionOnAMixedToolWithOnlyAReadGrant(): void
    {
        $tool = $this->mixedSkill();
        $permissionChecker = (new FakePermissionChecker())
            ->withDecision('mixed_skill', 'read', true)
            ->withDecision('mixed_skill', 'write', false);
        $registry = new ToolRegistry($permissionChecker, [$tool]);

        self::assertTrue($registry->isCallAllowed($tool, ['action' => 'view'], self::ADMIN_USER_ID));
        self::assertFalse($registry->isCallAllowed($tool, ['action' => 'do'], self::ADMIN_USER_ID));
    }

    #[Test]
    public function itTreatsAMissingActionOnAMixedToolAsWrite(): void
    {
        $tool = $this->mixedSkill();
        $permissionChecker = (new FakePermissionChecker())
            ->withDecision('mixed_skill', 'read', true)
            ->withDecision('mixed_skill', 'write', false);
        $registry = new ToolRegistry($permissionChecker, [$tool]);

        self::assertFalse($registry->isCallAllowed($tool, [], self::ADMIN_USER_ID));
    }

    #[Test]
    public function itTreatsAnUnknownActionOnAMixedToolAsWrite(): void
    {
        $tool = $this->mixedSkill();
        $permissionChecker = (new FakePermissionChecker())
            ->withDecision('mixed_skill', 'read', true)
            ->withDecision('mixed_skill', 'write', false);
        $registry = new ToolRegistry($permissionChecker, [$tool]);

        self::assertFalse($registry->isCallAllowed($tool, ['action' => 'bogus'], self::ADMIN_USER_ID));
    }

    #[Test]
    public function itAlwaysChecksReadForAReadOnlyToolRegardlessOfInput(): void
    {
        $tool = $this->readOnlySkill();
        $permissionChecker = (new FakePermissionChecker())->withDecision('read_only_skill', 'read', true);
        $registry = new ToolRegistry($permissionChecker, [$tool]);

        self::assertTrue($registry->isCallAllowed($tool, [], self::ADMIN_USER_ID));
        self::assertTrue($registry->isCallAllowed($tool, ['action' => 'bogus'], self::ADMIN_USER_ID));
    }

    #[Test]
    public function itAlwaysChecksWriteForAWriteOnlyToolRegardlessOfInput(): void
    {
        $tool = $this->writeOnlySkill();
        $permissionChecker = (new FakePermissionChecker())
            ->withDecision('write_only_skill', 'read', true)
            ->withDecision('write_only_skill', 'write', false);
        $registry = new ToolRegistry($permissionChecker, [$tool]);

        self::assertFalse($registry->isCallAllowed($tool, [], self::ADMIN_USER_ID));
        self::assertFalse($registry->isCallAllowed($tool, ['action' => 'do'], self::ADMIN_USER_ID));
    }

    #[Test]
    public function itAllowsEverythingWhenNoPermissionCheckerIsWired(): void
    {
        $tool = $this->mixedSkill();
        $registry = new ToolRegistry(null, [$tool]);

        self::assertSame(['mixed_skill' => $tool], $registry->getEnabledTools(self::ADMIN_USER_ID));
        self::assertSame($tool, $registry->getTool('mixed_skill', self::ADMIN_USER_ID));
        self::assertTrue($registry->isCallAllowed($tool, ['action' => 'view'], self::ADMIN_USER_ID));
        self::assertTrue($registry->isCallAllowed($tool, ['action' => 'do'], self::ADMIN_USER_ID));

        $definitions = $registry->getToolDefinitions(self::ADMIN_USER_ID);
        self::assertSame(['view', 'do'], $definitions[0]['parameters']['properties']['action']['enum']);
    }

    #[Test]
    public function itLeavesOutToolsThatAreNotAvailableOnThisStore(): void
    {
        $available = new FakeAvailabilityAwareTool('stock_level_msi', true);
        $unavailable = new FakeAvailabilityAwareTool('stock_level', false);
        $registry = new ToolRegistry(null, [$available, $unavailable]);

        self::assertSame([$available], array_values($registry->getAllTools()));
        self::assertSame(['stock_level_msi' => $available], $registry->getEnabledTools(self::ADMIN_USER_ID));
        self::assertNull($registry->getToolByName('stock_level'));
        self::assertNull($registry->getTool('stock_level', self::ADMIN_USER_ID));
    }

    #[Test]
    public function providersAddTheirToolsAfterTheOnesListedInDi(): void
    {
        $provided = new FakeTool('rma_manager', ['list'], ['list']);
        $registry = new ToolRegistry(null, [$this->cacheManager], [$this->provider($provided)]);

        self::assertSame(['cache_manager', 'rma_manager'], array_keys($registry->getEnabledTools(self::ADMIN_USER_ID)));
        self::assertSame($provided, $registry->getToolByName('rma_manager'));
    }

    /**
     * A manifest cannot take over a built-in tool by reusing its name, nor can a later provider take
     * over an earlier one's tool.
     */
    #[Test]
    public function aProvidedToolWithATakenNameIsLeftOut(): void
    {
        $shadow = new FakeTool('cache_manager', ['flush_everything'], []);
        $first = new FakeTool('rma_manager', ['list'], ['list']);
        $second = new FakeTool('rma_manager', ['delete'], []);
        $providers = [$this->provider($shadow, $first), $this->provider($second)];
        $registry = new ToolRegistry(null, [$this->cacheManager], $providers);

        self::assertSame($this->cacheManager, $registry->getToolByName('cache_manager'));
        self::assertSame($first, $registry->getToolByName('rma_manager'));
        self::assertCount(2, $registry->getAllTools());
    }

    #[Test]
    public function aProvidedToolThatIsNotAvailableIsDroppedLikeAnyOther(): void
    {
        $unavailable = new FakeAvailabilityAwareTool('rma_manager', false);
        $registry = new ToolRegistry(null, [$this->cacheManager], [$this->provider($unavailable)]);

        self::assertNull($registry->getToolByName('rma_manager'));
        self::assertSame([$this->cacheManager], array_values($registry->getAllTools()));
    }

    #[Test]
    public function aProviderThatThrowsOrReturnsSomethingElseLosesOnlyItsOwnTools(): void
    {
        $throwing = new class implements ToolProviderInterface {
            public function getTools(): array
            {
                throw new \RuntimeException('log directory not writable');
            }
        };
        $sloppy = new class implements ToolProviderInterface {
            public function getTools(): array
            {
                return ['not a tool', null];
            }
        };
        $good = new FakeTool('rma_manager', ['list'], ['list']);

        $registry = new ToolRegistry(null, [$this->cacheManager], [$throwing, $sloppy, $this->provider($good)]);

        self::assertSame(['cache_manager', 'rma_manager'], array_keys($registry->getEnabledTools(self::ADMIN_USER_ID)));
    }

    /**
     * Providers are an addition: the tools listed in di.xml are kept exactly as before, keys and
     * all, also when two of them carry one name.
     */
    #[Test]
    public function theToolsListedInDiAreKeptAsTheyWereWithOrWithoutProviders(): void
    {
        $twin = new FakeTool('cache_manager', ['other'], []);
        $tools = ['cache' => $this->cacheManager, 'twin' => $twin];

        $without = new ToolRegistry(null, $tools);
        $with = new ToolRegistry(null, $tools, [$this->provider(new FakeTool('rma_manager', ['list'], ['list']))]);

        self::assertSame($tools, $without->getAllTools());
        self::assertSame(['cache', 'twin', 0], array_keys($with->getAllTools()));
        self::assertSame($this->cacheManager, $with->getToolByName('cache_manager'), 'the first, as before');
    }

    #[Test]
    public function whatAProviderThrewIsLogged(): void
    {
        $throwing = new class implements ToolProviderInterface {
            public function getTools(): array
            {
                throw new \RuntimeException('provider broke');
            }
        };
        $logger = new FakeLogger();
        $reporter = new ErrorReporter(new ErrorLogger($logger, new Json()), new PiiHeuristic());

        $registry = new ToolRegistry(null, [$this->cacheManager], [$throwing], $reporter);

        self::assertCount(1, $registry->getAllTools());
        self::assertStringContainsString('ToolProvider', implode("\n", $logger->getMessages()));
        self::assertStringContainsString('provider broke', implode("\n", $logger->getMessages()));
    }

    private function provider(\MagoAssistant\Mago\Api\Tool\ToolInterface ...$tools): ToolProviderInterface
    {
        return new class ($tools) implements ToolProviderInterface {
            /** @param \MagoAssistant\Mago\Api\Tool\ToolInterface[] $tools */
            public function __construct(private readonly array $tools)
            {
            }

            public function getTools(): array
            {
                return $this->tools;
            }
        };
    }

    /**
     * A tool from another module is not offered to the model until the admin is given it: holding
     * the assistant's own read and write grants leaves its name and actions out of every list.
     */
    #[Test]
    public function aToolFromAnotherModuleIsLeftOutUntilTheAdminIsGivenIt(): void
    {
        $tool = new FakeOptInTool('rma', ['search', 'approve'], ['search']);
        $blanket = (new FakePermissionChecker())
            ->withDecision('rma', 'read', true)
            ->withDecision('rma', 'write', true);
        $registry = new ToolRegistry($blanket, [$tool]);

        self::assertSame([], $registry->getEnabledTools(7));
        self::assertSame([], $registry->getToolDefinitions(7));
        self::assertNull($registry->getTool('rma', 7));
        self::assertFalse($registry->isGranted($tool, 7));
        self::assertFalse($registry->hasWriteAccess($tool, 7));
        self::assertFalse($registry->isCallAllowed($tool, ['action' => 'search'], 7));
        self::assertSame([$tool], $registry->getAllTools(), 'it is still listed on the Skills page');
    }

    #[Test]
    public function aToolFromAnotherModuleIsOfferedAsFarAsItWasGiven(): void
    {
        $tool = new FakeOptInTool('rma', ['search', 'approve'], ['search']);
        $read = new ToolRegistry((new FakePermissionChecker())->withExplicitGrant('rma', 'read'), [$tool]);
        $write = new ToolRegistry(
            (new FakePermissionChecker())->withExplicitGrant('rma', 'read')->withExplicitGrant('rma', 'write'),
            [$tool]
        );

        self::assertSame(['search'], $read->getToolDefinitions(7)[0]['parameters']['properties']['action']['enum']);
        self::assertTrue($read->isGranted($tool, 7));
        self::assertTrue($read->isCallAllowed($tool, ['action' => 'search'], 7));
        self::assertFalse($read->isCallAllowed($tool, ['action' => 'approve'], 7));
        self::assertSame(
            ['search', 'approve'],
            $write->getToolDefinitions(7)[0]['parameters']['properties']['action']['enum']
        );
        self::assertTrue($write->isCallAllowed($tool, ['action' => 'approve'], 7));
    }

    /**
     * The ways of not having it all leave it out: a Disabled row (no explicit grant), a call
     * without an admin, and a read row on a tool that only writes.
     */
    #[Test]
    public function aToolFromAnotherModuleStaysOutForADisabledRowNoAdminAndAReadRowOnAWriteOnlyTool(): void
    {
        $tool = new FakeOptInTool('rma', ['search', 'approve'], ['search']);
        $writeOnly = new FakeOptInTool('rma_close', ['close'], []);
        $disabled = (new FakePermissionChecker())->withDecision('rma', 'read', false);
        $readRow = (new FakePermissionChecker())->withExplicitGrant('rma_close', 'read');
        $granted = (new FakePermissionChecker())->withExplicitGrant('rma', 'read')->onlyForAdmin(7);

        self::assertSame([], (new ToolRegistry($disabled, [$tool]))->getEnabledTools(7));
        self::assertSame([], (new ToolRegistry($granted, [$tool]))->getEnabledTools(null));
        self::assertSame([], (new ToolRegistry($granted, [$tool]))->getToolDefinitions(8));
        self::assertCount(1, (new ToolRegistry($granted, [$tool]))->getEnabledTools(7));
        self::assertSame([], (new ToolRegistry($readRow, [$writeOnly]))->getEnabledTools(7));
        self::assertFalse((new ToolRegistry($readRow, [$writeOnly]))->isGranted($writeOnly, 7));
    }

    /**
     * A registry built without a permission checker has nothing to give the tool with, so it stays
     * out there too.
     */
    #[Test]
    public function aToolFromAnotherModuleStaysOutWithoutAPermissionChecker(): void
    {
        $tool = new FakeOptInTool('rma', ['search'], ['search']);
        $registry = new ToolRegistry(null, [$tool]);

        self::assertSame([], $registry->getEnabledTools(7));
        self::assertFalse($registry->isGranted($tool, 7));
        self::assertFalse($registry->isCallAllowed($tool, ['action' => 'search'], 7));
    }

    /**
     * A per-user tool without a grant stays in the list, so the model learns from ToolAccess that it
     * is not granted instead of answering with another tool. An explicit Disabled row still hides it.
     */
    #[Test]
    public function aPerUserToolStaysOfferedWithoutAGrantAndHiddenWhenDisabled(): void
    {
        $tool = new FakeTool('issue_tracker', ['list'], ['list'], Acl::MAGO_PER_USER);
        $blanketOnly = (new FakePermissionChecker())->withDecision('issue_tracker', 'read', true);
        $disabled = (new FakePermissionChecker())->withDecision('issue_tracker', 'read', false);

        self::assertSame([$tool], array_values((new ToolRegistry($blanketOnly, [$tool]))->getEnabledTools(7)));
        self::assertSame([], (new ToolRegistry($disabled, [$tool]))->getEnabledTools(7));
    }

    /**
     * Holding assistant_write is not having been given a per-user tool: without an explicit row the
     * model is offered its read actions only, and the legend and command menu leave it out (#220)
     */
    #[Test]
    public function anUngrantedPerUserToolIsOfferedReadOnlyAndNotAsGranted(): void
    {
        $tool = new FakeTool('issue_tracker', ['list', 'create'], ['list'], Acl::MAGO_PER_USER);
        $blanket = (new FakePermissionChecker())
            ->withDecision('issue_tracker', 'read', true)
            ->withDecision('issue_tracker', 'write', true);
        $registry = new ToolRegistry($blanket, [$tool]);

        self::assertSame(['list'], $registry->getToolDefinition($tool, 7)['parameters']['properties']['action']['enum']);
        self::assertFalse($registry->hasWriteAccess($tool, 7));
        self::assertFalse($registry->isGranted($tool, 7));
    }

    /**
     * Narrowing a tool without read actions would leave the model nothing to call and so nothing
     * to relay: a write-only per-user tool keeps its actions and is refused on the call (#217)
     */
    #[Test]
    public function anUngrantedWriteOnlyPerUserToolKeepsItsActions(): void
    {
        $tool = new FakeTool('issue_tracker', ['create'], [], Acl::MAGO_PER_USER);
        $blanket = (new FakePermissionChecker())->withDecision('issue_tracker', 'write', true);
        $registry = new ToolRegistry($blanket, [$tool]);

        self::assertSame([$tool], array_values($registry->getEnabledTools(7)));
        self::assertSame(['create'], $registry->getToolDefinition($tool, 7)['parameters']['properties']['action']['enum']);
        self::assertFalse($registry->isGranted($tool, 7));
    }

    #[Test]
    public function anExplicitGrantGivesThePerUserToolItsGrantedActions(): void
    {
        $tool = new FakeTool('issue_tracker', ['list', 'create'], ['list'], Acl::MAGO_PER_USER);
        $readRow = (new FakePermissionChecker())
            ->withDecision('issue_tracker', 'read', true)
            ->withExplicitGrant('issue_tracker', 'read');
        $writeRow = (new FakePermissionChecker())
            ->withDecision('issue_tracker', 'read', true)
            ->withExplicitGrant('issue_tracker', 'read')
            ->withExplicitGrant('issue_tracker', 'write');

        self::assertTrue((new ToolRegistry($readRow, [$tool]))->isGranted($tool, 7));
        self::assertFalse((new ToolRegistry($readRow, [$tool]))->hasWriteAccess($tool, 7));
        self::assertTrue((new ToolRegistry($writeRow, [$tool]))->hasWriteAccess($tool, 7));
        self::assertSame(
            ['list', 'create'],
            (new ToolRegistry($writeRow, [$tool]))->getToolDefinition($tool, 7)['parameters']['properties']['action']['enum']
        );
    }

    #[Test]
    public function aToolGatedByTheRoleCountsAsGranted(): void
    {
        self::assertTrue($this->registry(['cache_manager' => 'read'])->isGranted($this->cacheManager, self::ADMIN_ID));
    }
}
