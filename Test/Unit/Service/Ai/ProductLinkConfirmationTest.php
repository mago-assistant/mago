<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Ai;

use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Logger\DebugLogger;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Model\Ai\CompositePromptContributor;
use MagoAssistant\Mago\Model\Conversation\CompositePolicy;
use MagoAssistant\Mago\Model\WebApi\ChatManagement;
use MagoAssistant\Mago\Service\Acl\ToolAccess;
use MagoAssistant\Mago\Service\Ai\AnswerWidgets;
use MagoAssistant\Mago\Service\Ai\ChatService;
use MagoAssistant\Mago\Service\Conversation\ConfirmationChanged;
use MagoAssistant\Mago\Service\Conversation\ConfirmationClaim;
use MagoAssistant\Mago\Service\Conversation\ListedConversations;
use MagoAssistant\Mago\Service\Conversation\ProposalSuperseder;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Form\PageContextHolder;
use MagoAssistant\Mago\Service\Media\ImageAttachmentValidator;
use MagoAssistant\Mago\Service\Privacy\ConversationVault;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductLinks;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductLinks\AddLinksAction;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductLinks\ChangeLines;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductLinks\LinkPlanner;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductLinks\LinkType;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductLinks\ProductLinkGatewayInterface;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductLinks\RemoveLinksAction;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductLinks\SetPositionsAction;
use MagoAssistant\Mago\Service\Skills\Marketing\CouponManager;
use MagoAssistant\Mago\Service\Skills\Marketing\CouponManager\CreateCouponAction;
use MagoAssistant\Mago\Service\Skills\Marketing\CouponManager\RuleState;
use MagoAssistant\Mago\Service\Store\StoreScopeContext;
use MagoAssistant\Mago\Service\Time\StoreTime;
use MagoAssistant\Mago\Service\Tool\ConfirmationLimits;
use MagoAssistant\Mago\Service\Tool\ToolCallGate;
use MagoAssistant\Mago\Service\Tool\ToolRegistry;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAction;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAuthorization;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeChatClient;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConfigRepository;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConversationRepository;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeInternalApiClient;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLogger;
use MagoAssistant\Mago\Test\Unit\Fakes\FakePermissionChecker;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeProductLinkGateway;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeScopeConfig;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeSkill;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeStoreManager;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeUsageLogger;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeUserContext;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The catalog and the merchant's limits can change between preview and confirmation (#436, #438).
 */
final class ProductLinkConfirmationTest extends TestCase
{
    private const ADMIN_ID = 7;
    private const LINK_LIMIT = 'mago/tools/product_links_per_confirmation';
    private const CODE_LIMIT = 'mago/tools/coupon_codes_per_confirmation';

    private FakeChatClient $client;
    private FakeInternalApiClient $coupons;
    private FakeAction $updatePage;
    private PrivacyService $privacy;

    protected function setUp(): void
    {
        $vault = new ConversationVault();
        $this->privacy = new PrivacyService(new PrivacyFilter($vault, new PiiHeuristic()), $vault, new PiiHeuristic());
        $this->client = new FakeChatClient();
        $this->coupons = (new FakeInternalApiClient())
            ->withResponse('GET', 'salesRules/5', ['name' => 'Summer sale', 'coupon_type' => 'AUTO'])
            ->withResponse('POST', 'coupons/generate', ['AB12CD34']);
        $this->updatePage = new FakeAction('update_page', false);
    }

    /** @param list<array<string, mixed>> $calls */
    private function queueProposal(array $calls): void
    {
        // The first provider turn receives the skill instructions before it proposes the write again.
        $proposal = ['content' => '', 'tool_calls' => $calls];
        $this->client->withTurn($proposal)->withTurn($proposal);
    }

    /** @param array<string, string> $limits */
    private function withProductLinks(ProductLinkGatewayInterface $gateway, array $limits = []): ChatService
    {
        $auth = new FakeAuthorization();
        $permissions = (new FakePermissionChecker())->withDecision('product_links', 'write', true)
            ->withDecision('coupon_manager', 'write', true)
            ->withDecision('cms_data', 'write', true);
        $planner = new LinkPlanner($gateway);
        $lines = new ChangeLines();
        $registry = new ToolRegistry($permissions, [
            new CouponManager($auth, [
                'create_coupon' => new CreateCouponAction(
                    $this->coupons,
                    $this->createStub(SecureAdminUrl::class),
                    new RuleState($this->createStub(StoreTime::class))
                ),
            ]),
            new ProductLinks($auth, [
                'remove_links' => new RemoveLinksAction($planner, $gateway, $lines),
                'add_links' => new AddLinksAction($planner, $gateway, $lines),
                'set_positions' => new SetPositionsAction($planner, $gateway, $lines),
            ]),
            new FakeSkill('cms_data', $auth, ['update_page' => $this->updatePage]),
        ]);
        $config = (new FakeConfigRepository())->withMaxToolIterations(5)->withMaxResponseTokens(4000);
        $errors = new ErrorLogger(new FakeLogger(), new Json());

        return new ChatService(
            $config,
            $this->client,
            $registry,
            new DebugLogger(new FakeLogger(), new Json(), $config),
            new ErrorReporter($errors, new PiiHeuristic()),
            new FakeUsageLogger(),
            new StoreScopeContext(new FakeStoreManager()),
            new AnswerWidgets($errors),
            new PageContextHolder(),
            $this->privacy,
            new ToolCallGate($registry, new ToolAccess($auth, $permissions)),
            $errors,
            new CompositePromptContributor(),
            new ConfirmationLimits(new FakeScopeConfig($limits))
        );
    }

    /** @return array<string, mixed> */
    private function removeAll(): array
    {
        return ['id' => 'remove', 'name' => 'product_links', 'input' => [
            'action' => 'remove_links', 'skus' => ['A'], 'link_type' => 'related',
        ]];
    }

    /** @return array<string, mixed> */
    private function codes(string $id, mixed $quantity): array
    {
        return ['id' => $id, 'name' => 'coupon_manager', 'input' => [
            'action' => 'create_coupon', 'rule_id' => 5, 'quantity' => $quantity,
        ]];
    }

    /** @return array<string, mixed> */
    private function addLinks(string $id, string $sku, string ...$linkedSkus): array
    {
        return ['id' => $id, 'name' => 'product_links', 'input' => [
            'action' => 'add_links', 'skus' => [$sku], 'linked_skus' => $linkedSkus, 'link_type' => 'related',
        ]];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, list<array<string, mixed>>>} The reply and its events */
    private function chat(ChatService $service): array
    {
        $events = [];
        $reply = $service->processMessageStreaming(
            [['role' => 'user', 'content' => 'Change the links']],
            static function (string $event, array $data) use (&$events): void {
                $events[$event][] = $data;
            },
            null,
            self::ADMIN_ID
        );

        return [$reply, $events];
    }

    private function catalogWithLinks(int $count): FakeProductLinkGateway
    {
        $catalog = (new FakeProductLinkGateway())->withProducts('A');
        for ($i = 1; $i <= $count; $i++) {
            $catalog->withProducts('T-' . $i)->withLink('A', LinkType::Related, 'T-' . $i, $i);
        }
        return $catalog;
    }

    private function restChat(ChatService $service, FakeConversationRepository $repository): ChatManagement
    {
        $json = new Json();
        $policy = new CompositePolicy();
        return new ChatManagement(
            $service,
            $repository,
            new FakeUserContext(self::ADMIN_ID),
            $json,
            new ErrorReporter(new ErrorLogger(new FakeLogger(), $json), new PiiHeuristic()),
            $this->privacy,
            new ConfirmationClaim($repository, $json, $policy),
            new ListedConversations($repository, $policy),
            $policy,
            new ProposalSuperseder($repository, $json),
            new ImageAttachmentValidator($json)
        );
    }

    #[Test]
    public function restCountsAllCouponCallsAndAllowsExactlyTheLimit(): void
    {
        $this->queueProposal([$this->codes('a', '60') + ['bulk' => ['total' => 1]], $this->codes('b', 40)]);
        $rest = $this->restChat($this->withProductLinks(new FakeProductLinkGateway()), new FakeConversationRepository());
        $json = new Json();
        $reply = $json->unserialize($rest->sendMessage('Generate two batches of codes'));
        self::assertTrue($reply['pending_confirmation']);
        self::assertSame(
            ['type' => 'coupon_codes', 'count' => 60, 'total' => 100, 'limit' => 100],
            $reply['tool_calls_display'][0]['bulk']
        );
        self::assertSame(100, $reply['tool_calls'][1]['bulk']['total']);
        self::assertTrue($json->unserialize($rest->confirmAction($reply['message_id'], true, ['a', 'b']))['success']);
        $posts = $this->coupons->callsOf('POST');
        self::assertCount(2, $posts);
        self::assertSame(60, $posts[0]['payload']['couponSpec']['quantity']);
        self::assertSame(40, $posts[1]['payload']['couponSpec']['quantity']);
    }

    #[Test]
    public function neitherChatNorRestOffersOrRetriesPartOfAnOversizedProposal(): void
    {
        $calls = [$this->codes('a', 80), $this->codes('b', 80), $this->codes('c', 80)];
        $this->queueProposal($calls);
        $service = $this->withProductLinks(new FakeProductLinkGateway());
        $events = [];
        $chat = $service->processMessageStreaming(
            [['role' => 'user', 'content' => 'Generate coupons']],
            static function (string $event) use (&$events): void {
                $events[] = $event;
            },
            null,
            self::ADMIN_ID
        );
        self::assertContains('text', $events);
        self::assertNotContains('confirm', $events);
        self::assertCount(1, $this->client->getRequests());
        $rest = $this->restChat($service, new FakeConversationRepository());
        $reply = (new Json())->unserialize($rest->sendMessage('Generate coupons'));
        self::assertCount(2, $this->client->getRequests());
        foreach ([$chat, $reply, $service->prepareToolConfirmation($calls, null, self::ADMIN_ID)] as $result) {
            self::assertFalse($result['pending_confirmation']);
            self::assertSame([], $result['tool_calls']);
            self::assertStringContainsString('240 coupon codes', $result['content']);
            self::assertStringContainsString('limit is 100', $result['content']);
        }
        self::assertSame([], $this->coupons->calls());
    }

    #[Test]
    public function chatShowsIndependentLimitsAndChecksOnlyTheSelectionAgainstCurrentSettings(): void
    {
        $catalog = $this->catalogWithLinks(41);
        $this->queueProposal([$this->codes('codes', 60), $this->removeAll()]);
        $service = $this->withProductLinks($catalog, [self::LINK_LIMIT => '50']);
        $events = [];
        $proposal = $service->processMessageStreaming(
            [['role' => 'user', 'content' => 'Generate codes and remove links']],
            static function (string $event, array $data) use (&$events): void {
                $events[$event] = $data;
            },
            null,
            self::ADMIN_ID
        );
        $expected = [
            ['type' => 'coupon_codes', 'count' => 60, 'total' => 60, 'limit' => 100],
            ['type' => 'product_links', 'count' => 41, 'total' => 41, 'limit' => 50],
        ];
        self::assertSame($expected, array_column($events['confirm']['tools'], 'bulk'));
        self::assertSame($expected, array_column($proposal['tool_calls'], 'bulk'));

        $current = $this->withProductLinks($catalog, [self::LINK_LIMIT => '40']);
        $calls = $proposal['tool_calls'];
        $calls[1]['bulk'] = ['count' => 0, 'total' => 0, 'limit' => 200];
        try {
            $current->executeConfirmedTools($calls, self::ADMIN_ID, static function (): void {
                self::fail('A write started before checking the new limit.');
            });
            self::fail('The lowered limit was ignored.');
        } catch (ConfirmationChanged $change) {
            self::assertStringContainsString('41 product link changes', $change->getMessage());
            self::assertStringContainsString('limit is 40', $change->getMessage());
            self::assertSame([], $change->toolCalls);
            self::assertSame([], $catalog->appliedChanges());
            self::assertSame([], $this->coupons->callsOf('POST'));
        }
        $results = $current->executeConfirmedTools($calls, self::ADMIN_ID, null, ['codes']);
        self::assertTrue($results['remove']['skipped']);
        self::assertCount(1, $this->coupons->callsOf('POST'));
        self::assertSame([], $catalog->appliedChanges());
    }

    #[Test]
    public function aLargerCatalogBlocksTheEntireRestSelectionBeforeOfferingAnyReplacement(): void
    {
        $limits = [self::LINK_LIMIT => '50'];
        $this->queueProposal([$this->codes('codes', 60), $this->removeAll()]);
        $repository = new FakeConversationRepository();
        $before = $this->withProductLinks($this->catalogWithLinks(41), $limits);
        $json = new Json();
        $card = $json->unserialize($this->restChat($before, $repository)->sendMessage('Generate codes and remove links'));
        $catalog = $this->catalogWithLinks(51);
        $now = $this->withProductLinks($catalog, $limits);
        $rest = $this->restChat($now, $repository);
        $reply = $json->unserialize($rest->confirmAction($card['message_id'], true, ['codes', 'remove']));
        self::assertFalse($reply['success']);
        self::assertFalse($reply['pending_confirmation']);
        self::assertTrue($reply['tool_results']['codes']['skipped']);
        self::assertTrue($reply['tool_results']['remove']['skipped']);
        self::assertStringContainsString('51 product link changes', $reply['content']);
        self::assertStringContainsString('limit is 50', $reply['content']);
        self::assertSame([], $catalog->appliedChanges());
        self::assertSame([], $this->coupons->callsOf('POST'));
    }

    #[Test]
    public function bothDirectionsAndRemovalsShareOneLimitButExistingLinksCostNothing(): void
    {
        $targets = array_map(static fn (int $n): string => 'B-' . $n, range(1, 15));
        $catalog = $this->catalogWithLinks(21)->withProducts('B', ...$targets);
        $add = ['id' => 'add', 'name' => 'product_links', 'input' => [
            'action' => 'add_links', 'skus' => ['B'], 'link_type' => 'related',
            'linked_skus' => $targets, 'two_way' => true,
        ]];
        $service = $this->withProductLinks($catalog, [self::LINK_LIMIT => '50']);
        $calls = [$add, $this->removeAll()];
        $refused = $service->prepareToolConfirmation($calls, null, self::ADMIN_ID);
        self::assertFalse($refused['pending_confirmation']);
        self::assertStringContainsString('51 product link changes', $refused['content']);
        $catalog->withLink('B', LinkType::Related, 'B-1', 1);
        $card = $service->prepareToolConfirmation($calls, null, self::ADMIN_ID);
        self::assertSame(29, $card['tool_calls'][0]['bulk']['count']);
        self::assertSame(50, $card['tool_calls'][1]['bulk']['total']);
        $service->executeConfirmedTools($card['tool_calls'], self::ADMIN_ID);
        self::assertCount(2, $catalog->appliedChanges());
        self::assertSame(29, $catalog->appliedChanges()[0]->changeCount());
        self::assertSame(21, $catalog->appliedChanges()[1]->changeCount());
    }

    #[Test]
    public function restRecountsOnlySelectedCallsAfterTheMerchantLowersTheLimit(): void
    {
        $repository = new FakeConversationRepository();
        $catalog = $this->catalogWithLinks(41);
        $this->queueProposal([$this->codes('a', 40), $this->codes('b', 60), $this->removeAll()]);
        $before = $this->restChat($this->withProductLinks($catalog), $repository);
        $json = new Json();
        $card = $json->unserialize($before->sendMessage('Generate codes and remove links'));
        $current = $this->withProductLinks($catalog, [self::CODE_LIMIT => '60', self::LINK_LIMIT => '50']);
        $rest = $this->restChat($current, $repository);
        $reply = $json->unserialize($rest->confirmAction($card['message_id'], true, ['b', 'remove']));
        self::assertTrue($reply['success']);
        self::assertTrue($reply['tool_results']['a']['skipped']);
        self::assertCount(1, $this->coupons->callsOf('POST'));
        self::assertSame(60, $this->coupons->callsOf('POST')[0]['payload']['couponSpec']['quantity']);
        self::assertSame(41, $catalog->appliedChanges()[0]->changeCount());
    }

    #[Test]
    public function raisingConfirmationLimitsDoesNotLiftThePerCallCaps(): void
    {
        $catalog = $this->catalogWithLinks(201);
        $service = $this->withProductLinks($catalog, [self::CODE_LIMIT => '500', self::LINK_LIMIT => '500']);
        $allowed = $service->prepareToolConfirmation([$this->codes('a', 100), $this->codes('b', 100)], null, self::ADMIN_ID);
        self::assertSame(200, $allowed['tool_calls'][0]['bulk']['total']);
        self::assertSame(500, $allowed['tool_calls'][0]['bulk']['limit']);
        $codes = $service->prepareToolConfirmation([$this->codes('codes', 101)], null, self::ADMIN_ID);
        self::assertFalse($codes['pending_confirmation']);
        self::assertStringContainsString('at most 100 coupon codes', $codes['content']);
        $links = $service->prepareToolConfirmation([$this->removeAll()], null, self::ADMIN_ID);
        self::assertFalse($links['pending_confirmation']);
        self::assertStringContainsString('200 per call', $links['content']);
    }

    #[Test]
    public function restStopsEverySelectedWriteWhenCouponGenerationIsDisabledWhileTheCardIsOpen(): void
    {
        $catalog = $this->catalogWithLinks(1);
        $repository = new FakeConversationRepository();
        $one = $this->codes('codes', 1);
        unset($one['input']['quantity']);
        $this->queueProposal([$this->removeAll(), $one]);
        $json = new Json();
        $before = $this->restChat($this->withProductLinks($catalog), $repository);
        $card = $json->unserialize($before->sendMessage('Remove links and generate a code'));
        self::assertSame(1, $card['tool_calls'][1]['bulk']['total']);
        $rest = $this->restChat($this->withProductLinks($catalog, [self::CODE_LIMIT => '0']), $repository);
        $reply = $json->unserialize($rest->confirmAction($card['message_id'], true, ['remove', 'codes']));
        self::assertFalse($reply['success']);
        self::assertFalse($reply['pending_confirmation']);
        self::assertStringContainsString('limit is 0', $reply['content']);
        self::assertSame([], $catalog->appliedChanges());
        self::assertSame([], $this->coupons->callsOf('POST'));
    }

    #[Test]
    public function anUnknownCouponQuantityStopsTheProposalAndAnyEarlierSelectedWrite(): void
    {
        $calls = [
            ['id' => 'page', 'name' => 'cms_data', 'input' => ['action' => 'update_page']],
            $this->codes('codes', ['60']),
        ];
        $service = $this->withProductLinks(new FakeProductLinkGateway());
        $proposal = $service->prepareToolConfirmation($calls, null, self::ADMIN_ID);
        self::assertFalse($proposal['pending_confirmation']);
        self::assertStringContainsString('coupon codes could not be verified', $proposal['content']);
        try {
            $service->executeConfirmedTools($calls, self::ADMIN_ID);
            self::fail('An unknown quantity was accepted.');
        } catch (ConfirmationChanged $change) {
            self::assertSame($proposal['content'], $change->getMessage());
            self::assertNull($this->updatePage->executedParams());
            self::assertSame([], $this->coupons->calls());
        }
    }

    #[Test]
    public function restRefusesAnUnreadablePlanAtBothStagesWithoutLeakingTheFailure(): void
    {
        $repository = new FakeConversationRepository();
        $calls = [$this->codes('codes', 60), $this->removeAll()];
        $this->queueProposal($calls);
        $json = new Json();
        $before = $this->restChat($this->withProductLinks($this->catalogWithLinks(1)), $repository);
        $card = $json->unserialize($before->sendMessage('Generate codes and remove links'));
        $gateway = $this->createMock(ProductLinkGatewayInterface::class);
        $gateway->method('findProducts')->willThrowException(new \RuntimeException('private data'));
        $gateway->expects(self::never())->method('apply');
        $rest = $this->restChat($this->withProductLinks($gateway), $repository);
        $confirmation = $json->unserialize($rest->confirmAction($card['message_id'], true, ['codes', 'remove']));
        self::assertFalse($confirmation['success']);
        $this->client->withTurn(['content' => '', 'tool_calls' => $calls]);
        $proposal = $json->unserialize($rest->sendMessage('Try again'));
        foreach ([$confirmation, $proposal] as $result) {
            self::assertFalse($result['pending_confirmation']);
            self::assertStringContainsString('could not be verified', $result['content']);
            self::assertStringNotContainsString('private data', $result['content']);
        }
        self::assertSame([], $this->coupons->callsOf('POST'));
    }

    #[Test]
    public function restRetiresTheOldCardAndOnlyTheFreshAcknowledgedProposalCanRunOnce(): void
    {
        $repository = new FakeConversationRepository();
        $before = (new FakeProductLinkGateway())->withProducts('A', 'B', 'C', 'D')
            ->withLink('A', LinkType::Related, 'B', 1)->withLink('A', LinkType::Related, 'C', 2);
        $this->queueProposal([$this->removeAll()]);
        $rest = $this->restChat($this->withProductLinks($before), $repository);
        $json = new Json();
        $original = $json->unserialize($rest->sendMessage('Remove all related products from A'));
        self::assertStringContainsString('removes B (position 1), C (position 2)', $original['tool_calls_display'][0]['impacts'][1]);
        self::assertArrayNotHasKey('write_fingerprint', $original['tool_calls'][0]);

        $now = (new FakeProductLinkGateway())->withProducts('A', 'B', 'C', 'D')
            ->withLink('A', LinkType::Related, 'B', 1)->withLink('A', LinkType::Related, 'D', 2);
        $rest = $this->restChat($this->withProductLinks($now), $repository);
        $reply = $json->unserialize($rest->confirmAction($original['message_id'], true));
        self::assertFalse($reply['success']);
        self::assertTrue($reply['pending_confirmation']);
        self::assertTrue($reply['tool_results']['remove']['skipped']);
        self::assertStringContainsString('removes B (position 1), D (position 2)', $reply['tool_calls_display'][0]['impacts'][1]);
        self::assertSame(2, $reply['tool_calls_display'][0]['bulk']['total']);
        self::assertNotSame($original['message_id'], $reply['message_id']);
        self::assertStringNotContainsString('write_fingerprint', $rest->getConversation($original['conversation_id']));
        self::assertStringContainsString('replaced this proposal', $rest->confirmAction($original['message_id'], true));
        self::assertStringContainsString('understand what it changes', $rest->confirmAction($reply['message_id']));
        self::assertSame(['A -related-> B @1', 'A -related-> D @2'], $now->linkSummary());

        self::assertTrue($json->unserialize($rest->confirmAction($reply['message_id'], true))['success']);
        self::assertStringContainsString('already been handled', $rest->confirmAction($reply['message_id'], true));
        self::assertSame([], $now->linkSummary());
        self::assertCount(1, $now->appliedChanges());
        $requests = $this->client->getRequests();
        $history = $requests[array_key_last($requests)];
        self::assertSame(['remove', $reply['tool_calls'][0]['id']], array_column($history, 'tool_call_id'));
        self::assertStringNotContainsString('write_fingerprint', (string)$json->serialize($history));
    }

    #[Test]
    public function aFailedLookupStopsTheBatchWithoutExposingTheExceptionOrOfferingAnUncheckedPlan(): void
    {
        $gateway = $this->createMock(ProductLinkGatewayInterface::class);
        $gateway->expects(self::once())->method('findProducts')->willThrowException(new \RuntimeException('private data'));
        $gateway->expects(self::never())->method('apply');
        $service = $this->withProductLinks($gateway);
        try {
            $service->executeConfirmedTools([
                ['id' => 'page', 'name' => 'cms_data', 'input' => ['action' => 'update_page']],
                $this->removeAll(),
            ], self::ADMIN_ID, static function (): void {
                self::fail('The first write started despite a failed lookup.');
            });
            self::fail('An unverifiable plan was accepted.');
        } catch (ConfirmationChanged $change) {
            self::assertNull($this->updatePage->executedParams());
            self::assertStringContainsString('could not be verified', $change->getMessage());
            self::assertStringNotContainsString('private data', $change->getMessage());
            self::assertSame([], $change->toolCalls);
        }
    }

    #[Test]
    public function replacingOneLinkStopsTheWholeSelectionAndOffersTheCurrentLinksForApproval(): void
    {
        $before = (new FakeProductLinkGateway())->withProducts('A', 'B', 'C', 'D')
            ->withLink('A', LinkType::Related, 'B', 1)->withLink('A', LinkType::Related, 'C', 2);
        $page = ['name' => 'cms_data', 'input' => ['action' => 'update_page']];
        $proposal = $this->withProductLinks($before)->prepareToolConfirmation([
            ['id' => 'first'] + $page, $this->removeAll(), ['id' => 'unchecked'] + $page,
        ], null, self::ADMIN_ID);
        self::assertStringContainsString('removes B (position 1), C (position 2)', $proposal['tool_calls'][1]['impacts'][1]);

        $now = (new FakeProductLinkGateway())->withProducts('A', 'B', 'C', 'D')
            ->withLink('A', LinkType::Related, 'B', 1)->withLink('A', LinkType::Related, 'D', 2);
        $service = $this->withProductLinks($now);
        $events = [];
        try {
            $service->executeConfirmedTools(
                $proposal['tool_calls'],
                self::ADMIN_ID,
                static function (string $type) use (&$events): void {
                    $events[] = $type;
                },
                ['first', 'remove']
            );
            self::fail('The stale confirmation ran. Remaining links: ' . implode(', ', $now->linkSummary()));
        } catch (ConfirmationChanged $change) {
            self::assertSame([], $events);
            self::assertNull($this->updatePage->executedParams());
            self::assertSame([], $now->appliedChanges());
            self::assertSame(['A -related-> B @1', 'A -related-> D @2'], $now->linkSummary());
            self::assertCount(2, $change->tools);
            self::assertStringContainsString('removes B (position 1), D (position 2)', $change->tools[1]['impacts'][1]);
            self::assertArrayNotHasKey('write_fingerprint', $change->tools[1]);
            self::assertNotSame('remove', $change->toolCalls[1]['id']);
            $service->executeConfirmedTools($change->toolCalls, self::ADMIN_ID);
            self::assertSame([], $now->linkSummary());
            self::assertCount(1, $now->appliedChanges());
        }
    }

    #[Test]
    public function chatLetsTheModelCorrectARefusedLinkChange(): void
    {
        $catalog = (new FakeProductLinkGateway())->withProducts('A', 'B');
        $service = $this->withProductLinks($catalog);
        $this->client->withTurn(['content' => '', 'tool_calls' => [$this->addLinks('typo', 'QA-TYPO', 'B')]])
            ->withTurn(['content' => '', 'tool_calls' => [$this->addLinks('fixed', 'A', 'B')]]);
        [$reply, $events] = $this->chat($service);

        self::assertTrue($reply['pending_confirmation']);
        self::assertSame(['fixed'], array_column($events['confirm'][0]['tools'], 'id'));
        self::assertArrayNotHasKey('text', $events, 'The refusal is written for the model, not for the admin.');
        $answers = array_column($this->client->getRequests()[1], 'content', 'tool_call_id');
        self::assertStringContainsString('Unknown SKU: QA-TYPO', $answers['typo']);
    }

    #[Test]
    public function restLetsTheModelCorrectARefusedLinkChange(): void
    {
        $catalog = (new FakeProductLinkGateway())->withProducts('A', 'B');
        $this->client->withTurn(['content' => '', 'tool_calls' => [$this->addLinks('typo', 'QA-TYPO', 'B')]])
            ->withTurn(['content' => '', 'tool_calls' => [$this->addLinks('fixed', 'A', 'B')]]);
        $rest = $this->restChat($this->withProductLinks($catalog), new FakeConversationRepository());
        $reply = (new Json())->unserialize($rest->sendMessage('Link B to QA-TYPO'));

        self::assertTrue($reply['pending_confirmation']);
        self::assertSame(['fixed'], array_column($reply['tool_calls'], 'id'));
        $answers = array_column($this->client->getRequests()[1], 'content', 'tool_call_id');
        self::assertStringContainsString('Unknown SKU: QA-TYPO', $answers['typo']);
        self::assertSame([], $catalog->appliedChanges());
    }

    #[Test]
    public function aRefusedLinkChangeKeepsTheOtherActionOnTheCard(): void
    {
        $catalog = (new FakeProductLinkGateway())->withProducts('A', 'B')->withLink('A', LinkType::Related, 'B', 1);
        $this->queueProposal([$this->codes('codes', 20), $this->addLinks('exists', 'A', 'B')]);
        $service = $this->withProductLinks($catalog);
        [$reply, $events] = $this->chat($service);

        self::assertTrue($reply['pending_confirmation']);
        [$codes, $refused] = $events['confirm'][0]['tools'];
        self::assertSame(['type' => 'coupon_codes', 'count' => 20, 'total' => 20, 'limit' => 100], $codes['bulk']);
        self::assertStringContainsString('Nothing to add', $refused['impacts'][0]);
        self::assertArrayNotHasKey('bulk', $refused);

        $service->executeConfirmedTools($reply['tool_calls'], self::ADMIN_ID, null, ['codes']);
        self::assertCount(1, $this->coupons->callsOf('POST'));
    }

    #[Test]
    public function anActionThatNoLongerAppliesLeavesTheOthersOnANewCard(): void
    {
        $catalog = (new FakeProductLinkGateway())->withProducts('A', 'B', 'C')->withLink('B', LinkType::Related, 'C', 1);
        $remove = $this->removeAll();
        $remove['input']['skus'] = ['B'];
        $before = $this->withProductLinks($catalog);
        $card = $before->prepareToolConfirmation(
            [$this->codes('codes', 20), $this->addLinks('add', 'A', 'B', 'C'), $remove],
            null,
            self::ADMIN_ID
        );
        self::assertSame(3, $card['tool_calls'][2]['bulk']['total']);

        $now = (new FakeProductLinkGateway())->withProducts('A', 'B', 'C');
        $service = $this->withProductLinks($now);
        try {
            $service->executeConfirmedTools($card['tool_calls'], self::ADMIN_ID, static function (): void {
                self::fail('A write started although one of the actions no longer applies.');
            });
            self::fail('The stale removal was accepted.');
        } catch (ConfirmationChanged $change) {
            self::assertStringContainsString('Nothing to remove', $change->getMessage());
            self::assertStringContainsString('Review the updated proposal', $change->getMessage());
            self::assertSame([], $now->appliedChanges());
            self::assertSame([], $this->coupons->callsOf('POST'));
            self::assertSame(['coupon_manager', 'product_links'], array_column($change->tools, 'name'));
            self::assertSame(20, $change->tools[0]['bulk']['total']);
            self::assertSame(2, $change->tools[1]['bulk']['total']);
            $service->executeConfirmedTools($change->toolCalls, self::ADMIN_ID);
            self::assertSame(['A -related-> B @1', 'A -related-> C @2'], $now->linkSummary());
            self::assertCount(1, $this->coupons->callsOf('POST'));
        }
    }

    /**
     * A call above its own cap is refused by its action, but the request still asked for that many.
     */
    #[Test]
    public function aCallAboveItsOwnCapStillCountsTowardsTheConfirmationLimit(): void
    {
        $service = $this->withProductLinks($this->catalogWithLinks(201));
        $this->client->withTurn(['content' => '', 'tool_calls' => [$this->codes('codes', 60), $this->removeAll()]]);
        [$links] = $this->chat($service);
        self::assertFalse($links['pending_confirmation']);
        self::assertStringContainsString('201 product link changes. The limit is 200', $links['content']);

        $this->client->withTurn(['content' => '', 'tool_calls' => [$this->codes('a', 150), $this->codes('b', 10)]]);
        [$codes] = $this->chat($service);
        self::assertFalse($codes['pending_confirmation']);
        self::assertStringContainsString('160 coupon codes. The limit is 100', $codes['content']);
        self::assertCount(2, $this->client->getRequests());
    }

    #[Test]
    public function aCallAboveItsOwnCapGoesBackToTheModelWhenTheMerchantAllowsMore(): void
    {
        $limits = [self::CODE_LIMIT => '500', self::LINK_LIMIT => '500'];
        $service = $this->withProductLinks($this->catalogWithLinks(201), $limits);
        $this->client->withTurn(['content' => '', 'tool_calls' => [$this->codes('codes', 101), $this->removeAll()]])
            ->withTurn(['content' => 'Please narrow the request.', 'tool_calls' => []]);
        [$reply] = $this->chat($service);

        self::assertSame('Please narrow the request.', $reply['content']);
        $answers = array_column($this->client->getRequests()[1], 'content', 'tool_call_id');
        self::assertStringContainsString('at most 100 coupon codes', $answers['codes']);
        self::assertStringContainsString('200 per call', $answers['remove']);
    }

    #[Test]
    public function aCoveredActionWithAControlCharacterGoesBackToTheModel(): void
    {
        $broken = $this->codes('codes', 10);
        $broken['input']['prefix'] = "SUMMER\u{0002}";
        $this->client->withTurn(['content' => '', 'tool_calls' => [$broken]])
            ->withTurn(['content' => 'Which prefix do you want?', 'tool_calls' => []]);
        [$reply] = $this->chat($this->withProductLinks(new FakeProductLinkGateway()));

        self::assertSame('Which prefix do you want?', $reply['content']);
        $answers = array_column($this->client->getRequests()[1], 'content', 'tool_call_id');
        self::assertStringContainsString('invisible control character', $answers['codes']);
        self::assertSame([], $this->coupons->calls());
    }

    #[Test]
    public function aRenameDoesNotInvalidateApprovalAndExecutionDoesNotPlanAThirdTime(): void
    {
        $before = (new FakeProductLinkGateway())->withProducts('A', 'B', 'C')->withLink('A', LinkType::Related, 'B', 1);
        $this->queueProposal([$this->removeAll()]);
        $events = [];
        $proposal = $this->withProductLinks($before)->processMessageStreaming(
            [['role' => 'user', 'content' => 'Remove all related products from A']],
            static function (string $event, array $data) use (&$events): void {
                $events[$event] = $data;
            },
            null,
            self::ADMIN_ID
        );
        self::assertArrayNotHasKey('write_fingerprint', $events['confirm']['tools'][0]);
        self::assertSame($events['confirm']['tools'][0]['impacts'], $proposal['tool_calls'][0]['impacts']);

        $now = (new FakeProductLinkGateway())->withProduct('A', 'Renamed')->withProducts('B', 'C')
            ->withLink('A', LinkType::Related, 'B', 1);
        $this->withProductLinks($now)->executeConfirmedTools(
            $proposal['tool_calls'],
            self::ADMIN_ID,
            static function (string $event, array $data) use ($now): void {
                if ($event === 'tool_status' && $data['status'] === 'running') {
                    // After verification, just before the save. C was never approved.
                    $now->withLink('A', LinkType::Related, 'C', 2);
                }
            }
        );
        self::assertCount(1, $now->appliedChanges());
        self::assertSame(['A -related-> C @2'], $now->linkSummary());
    }

    #[Test]
    public function anUncheckedStalePlanIsSkippedAndDoesNotBlockTheSelection(): void
    {
        $service = $this->withProductLinks(new FakeProductLinkGateway());
        $results = $service->executeConfirmedTools([
            $this->removeAll(),
            ['id' => 'page', 'name' => 'cms_data', 'input' => ['action' => 'update_page']],
        ], self::ADMIN_ID, null, ['page']);

        self::assertTrue($results['remove']['skipped']);
        self::assertSame('update_page', $results['page']['executed']);
    }

    #[Test]
    public function aLegacyCardWithoutAFingerprintRequiresANewApproval(): void
    {
        $catalog = (new FakeProductLinkGateway())->withProducts('A', 'B')->withLink('A', LinkType::Related, 'B', 1);
        try {
            $this->withProductLinks($catalog)->executeConfirmedTools([$this->removeAll()], self::ADMIN_ID);
            self::fail('An old card without a verifiable preview was accepted.');
        } catch (ConfirmationChanged $change) {
            self::assertSame([], $catalog->appliedChanges());
            self::assertNotEmpty($change->toolCalls[0]['write_fingerprint']);
            self::assertTrue($change->tools[0]['caution']);
        }
    }

    #[Test]
    public function anAlreadyCompletedRemovalLeavesNoNewCard(): void
    {
        $before = (new FakeProductLinkGateway())->withProducts('A', 'B')->withLink('A', LinkType::Related, 'B', 1);
        $calls = $this->withProductLinks($before)->prepareToolConfirmation([$this->removeAll()], null, self::ADMIN_ID);
        $now = (new FakeProductLinkGateway())->withProducts('A', 'B');
        try {
            $this->withProductLinks($now)->executeConfirmedTools($calls['tool_calls'], self::ADMIN_ID);
            self::fail('An already completed removal was accepted.');
        } catch (ConfirmationChanged $change) {
            self::assertStringContainsString('Nothing to remove', $change->getMessage());
            self::assertSame([], $change->toolCalls);
            self::assertSame([], $change->tools);
            self::assertSame([], $now->appliedChanges());
        }
    }

    #[Test]
    public function aNewLastPositionChangesWhereAnAdditionWouldLand(): void
    {
        $catalog = (new FakeProductLinkGateway())->withProducts('A', 'B', 'C')->withLink('A', LinkType::Related, 'B', 1);
        $service = $this->withProductLinks($catalog);
        $add = ['id' => 'add', 'name' => 'product_links', 'input' => [
            'action' => 'add_links', 'skus' => ['A'], 'linked_skus' => ['C'], 'link_type' => 'related',
        ]];
        $proposal = $service->prepareToolConfirmation([$add], null, self::ADMIN_ID);
        $catalog->withLink('A', LinkType::Related, 'B', 3);

        try {
            $service->executeConfirmedTools($proposal['tool_calls'], self::ADMIN_ID);
            self::fail('The position of the new link changed.');
        } catch (ConfirmationChanged $change) {
            self::assertSame([], $catalog->appliedChanges());
            self::assertStringContainsString('adds C (position 4)', $change->tools[0]['impacts'][1]);
            $service->executeConfirmedTools($change->toolCalls, self::ADMIN_ID);
            self::assertSame(['A -related-> B @3', 'A -related-> C @4'], $catalog->linkSummary());
        }
    }

    #[Test]
    public function movingOneProductAlsoChecksTheUnlistedLinksThatWouldMove(): void
    {
        $catalog = (new FakeProductLinkGateway())->withProducts('A', 'B', 'C', 'D')
            ->withLink('A', LinkType::Related, 'B', 1)->withLink('A', LinkType::Related, 'C', 2);
        $service = $this->withProductLinks($catalog);
        $move = ['id' => 'move', 'name' => 'product_links', 'input' => [
            'action' => 'set_positions', 'sku' => 'A', 'linked_skus' => ['C'], 'link_type' => 'related',
        ]];
        $proposal = $service->prepareToolConfirmation([$move], null, self::ADMIN_ID);
        self::assertSame(2, $proposal['tool_calls'][0]['bulk']['total']);
        $catalog->withLink('A', LinkType::Related, 'D', 0);

        try {
            $service->executeConfirmedTools($proposal['tool_calls'], self::ADMIN_ID);
            self::fail('The unlisted links changed.');
        } catch (ConfirmationChanged $change) {
            self::assertSame([], $catalog->appliedChanges());
            self::assertStringContainsString('D to position 2', $change->tools[0]['impacts'][1]);
        }
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function eachLinkWriteIsPlannedOnTheLinksTheOnesBeforeItLeave(bool $isPanel): void
    {
        $catalog = (new FakeProductLinkGateway())->withProducts('A', 'B', 'C', 'D')
            ->withLink('A', LinkType::Related, 'B', 1)->withLink('A', LinkType::Upsell, 'B', 7);
        $service = $this->withProductLinks($catalog);
        $calls = [
            $this->link('first', 'add_links', ['C']),
            $this->link('second', 'add_links', ['D']),
            $this->link('order', 'set_positions', ['D']),
        ];

        $proposal = $this->propose($service, $calls, $isPanel);

        self::assertSame([1, 1, 3], array_column(array_column($proposal, 'bulk'), 'count'));
        self::assertSame(5, $proposal[2]['bulk']['total']);
        self::assertStringContainsString('adds C (position 2)', $proposal[0]['impacts'][1]);
        self::assertStringContainsString('adds D (position 3)', $proposal[1]['impacts'][1]);
        self::assertSame('D to position 1, B to position 2, C to position 3.', $proposal[2]['impacts'][1]);
        self::assertSame([], $catalog->appliedChanges());
        $service->executeConfirmedTools($proposal, self::ADMIN_ID, null, ['first', 'second', 'order']);
        self::assertSame(
            ['A -related-> B @2', 'A -related-> C @3', 'A -related-> D @1', 'A -upsell-> B @7'],
            $catalog->linkSummary()
        );
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function aLinkRemovedEarlierOnTheCardCanBeAddedBack(bool $isPanel): void
    {
        $catalog = (new FakeProductLinkGateway())->withProducts('A', 'B', 'C')
            ->withLink('A', LinkType::Related, 'B', 1)->withLink('A', LinkType::Related, 'C', 2);
        $service = $this->withProductLinks($catalog);

        $proposal = $this->propose($service, [
            $this->link('remove', 'remove_links', ['B']),
            $this->link('add', 'add_links', ['B']),
        ], $isPanel);

        self::assertStringContainsString('removes B (position 1)', $proposal[0]['impacts'][1]);
        self::assertStringContainsString('adds B (position 3)', $proposal[1]['impacts'][1]);
        $results = $service->executeConfirmedTools($proposal, self::ADMIN_ID, null, ['remove', 'add']);
        self::assertSame(1, $results['add']['added_count']);
        self::assertSame(['A -related-> B @3', 'A -related-> C @2'], $catalog->linkSummary());
    }

    #[Test]
    public function removingAndRestoringTheSameLinkCountsAsTwoChanges(): void
    {
        $catalog = (new FakeProductLinkGateway())->withProducts('A', 'B')->withLink('A', LinkType::Related, 'B', 1);
        $service = $this->withProductLinks($catalog, [self::LINK_LIMIT => '1']);
        $this->queueProposal([$this->removeAll(), $this->addLinks('restore', 'A', 'B')]);

        [$reply, $events] = $this->chat($service);

        self::assertFalse($reply['pending_confirmation']);
        self::assertStringContainsString('2 product link changes. The limit is 1', $reply['content']);
        self::assertArrayNotHasKey('confirm', $events);
        self::assertSame([], $catalog->appliedChanges());
    }

    #[Test]
    public function leavingOutAnEarlierWriteAsksAgainWhenThatMovesALaterOne(): void
    {
        $catalog = (new FakeProductLinkGateway())->withProducts('A', 'B', 'C', 'D')
            ->withLink('A', LinkType::Related, 'B', 1);
        $service = $this->withProductLinks($catalog);
        $proposal = $this->propose($service, [
            $this->link('first', 'add_links', ['C']),
            $this->link('second', 'add_links', ['D']),
        ], true);

        try {
            $service->executeConfirmedTools($proposal, self::ADMIN_ID, null, ['second']);
            self::fail('D was saved at a position the card did not show.');
        } catch (ConfirmationChanged $change) {
            self::assertSame([], $catalog->appliedChanges());
            self::assertStringContainsString('differ from the preview', $change->getMessage());
            self::assertCount(1, $change->tools);
            self::assertSame(1, $change->tools[0]['bulk']['total']);
            self::assertStringContainsString('adds D (position 2)', $change->tools[0]['impacts'][1]);
            $service->executeConfirmedTools($change->toolCalls, self::ADMIN_ID);
            self::assertSame(['A -related-> B @1', 'A -related-> D @2'], $catalog->linkSummary());
        }
    }

    #[Test]
    public function aRefusalAtApprovalCarriesTheValuesBehindItsTokensForThePanel(): void
    {
        $token = $this->privacy->scrubText('anna@example.com');
        $call = $this->link('add', 'add_links', [$token]);
        $before = (new FakeProductLinkGateway())->withProducts('A', 'anna@example.com');
        $proposal = $this->propose($this->withProductLinks($before), [$call], true);

        try {
            $this->withProductLinks((new FakeProductLinkGateway())->withProducts('A'))
                ->executeConfirmedTools($proposal, self::ADMIN_ID);
            self::fail('A link to a deleted product was accepted.');
        } catch (ConfirmationChanged $change) {
            self::assertStringContainsString('Unknown SKU: ' . $token . '.', $change->getMessage());
            self::assertSame([$token => 'anna@example.com'], $change->tokens);
        }
    }

    #[Test]
    public function restShowsTheValuesInARefusalAndStoresTheTokens(): void
    {
        $repository = new FakeConversationRepository();
        $before = (new FakeProductLinkGateway())->withProducts('A', 'anna@example.com');
        $turn = ['content' => '', 'tool_calls' => [$this->link('add', 'add_links', ['mago://email_1'])]];
        $this->client->withTurn($turn)->withTurn($turn);
        $json = new Json();
        $original = $json->unserialize(
            $this->restChat($this->withProductLinks($before), $repository)
                ->sendMessage('Add anna@example.com to the related products of A')
        );

        $now = (new FakeProductLinkGateway())->withProducts('A');
        $reply = $json->unserialize(
            $this->restChat($this->withProductLinks($now), $repository)->confirmAction($original['message_id'], true)
        );

        self::assertFalse($reply['success']);
        self::assertStringContainsString('Unknown SKU: anna@example.com.', $reply['content']);
        self::assertStringContainsString('Unknown SKU: anna@example.com.', $reply['tool_results']['add']['reason']);
        $stored = (string)$json->serialize($repository->getMessages($original['conversation_id']));
        self::assertStringNotContainsString('anna@example.com', $stored);
        self::assertStringContainsString('email_1', $stored);
    }

    /**
     * @param list<string> $linkedSkus
     * @return array<string, mixed>
     */
    private function link(string $id, string $action, array $linkedSkus): array
    {
        $product = $action === 'set_positions' ? ['sku' => 'A'] : ['skus' => ['A']];

        return ['id' => $id, 'name' => 'product_links', 'input' => [
            'action' => $action, 'linked_skus' => $linkedSkus, 'link_type' => 'related',
        ] + $product];
    }

    /**
     * The stored calls of the card the model's proposal leads to, on the panel or over REST
     *
     * @param list<array<string, mixed>> $calls
     * @return array<int, array<string, mixed>>
     */
    private function propose(ChatService $service, array $calls, bool $isPanel): array
    {
        $this->queueProposal($calls);
        $messages = [['role' => 'user', 'content' => 'Change the related products of A']];
        $response = $isPanel
            ? $service->processMessageStreaming($messages, static fn () => null, null, self::ADMIN_ID)
            : $service->processMessage($messages, null, self::ADMIN_ID);
        self::assertTrue($response['pending_confirmation']);

        return $response['tool_calls'];
    }
}
