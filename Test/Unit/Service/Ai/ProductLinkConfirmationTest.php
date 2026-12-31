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
use MagoAssistant\Mago\Service\Store\StoreScopeContext;
use MagoAssistant\Mago\Service\Tool\ToolCallGate;
use MagoAssistant\Mago\Service\Tool\ToolRegistry;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAction;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAuthorization;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeChatClient;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConfigRepository;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConversationRepository;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLogger;
use MagoAssistant\Mago\Test\Unit\Fakes\FakePermissionChecker;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeProductLinkGateway;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeSkill;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeStoreManager;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeUsageLogger;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeUserContext;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Issue #436. Exercise the real chat and REST confirmation paths with a catalog that can
 * change between the preview and the request that claims it.
 */
final class ProductLinkConfirmationTest extends TestCase
{
    private const ADMIN_ID = 7;

    private FakeChatClient $client;
    private FakeAction $updatePage;
    private PrivacyService $privacy;

    protected function setUp(): void
    {
        $vault = new ConversationVault();
        $this->privacy = new PrivacyService(new PrivacyFilter($vault, new PiiHeuristic()), $vault, new PiiHeuristic());
        $this->client = new FakeChatClient();
        $this->updatePage = new FakeAction('update_page', false);
    }

    private function proposeRemoval(): void
    {
        // The first provider turn receives the skill instructions before it proposes the write again.
        $proposal = ['content' => '', 'tool_calls' => [$this->removeAll()]];
        $this->client->withTurn($proposal)->withTurn($proposal);
    }

    private function withProductLinks(ProductLinkGatewayInterface $gateway): ChatService
    {
        $auth = new FakeAuthorization();
        $permissions = (new FakePermissionChecker())->withDecision('product_links', 'write', true)
            ->withDecision('cms_data', 'write', true);
        $planner = new LinkPlanner($gateway);
        $lines = new ChangeLines();
        $registry = new ToolRegistry($permissions, [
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
            new CompositePromptContributor()
        );
    }

    /** @return array<string, mixed> */
    private function removeAll(): array
    {
        return ['id' => 'remove', 'name' => 'product_links', 'input' => [
            'action' => 'remove_links', 'skus' => ['A'], 'link_type' => 'related',
        ]];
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
    public function restRetiresTheOldCardAndOnlyTheFreshAcknowledgedProposalCanRunOnce(): void
    {
        $repository = new FakeConversationRepository();
        $before = (new FakeProductLinkGateway())->withProducts('A', 'B', 'C', 'D')
            ->withLink('A', LinkType::Related, 'B', 1)->withLink('A', LinkType::Related, 'C', 2);
        $this->proposeRemoval();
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
    public function aRenameDoesNotInvalidateApprovalAndExecutionDoesNotPlanAThirdTime(): void
    {
        $before = (new FakeProductLinkGateway())->withProducts('A', 'B', 'C')->withLink('A', LinkType::Related, 'B', 1);
        $this->proposeRemoval();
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
        // The first provider turn receives the skill instructions before it proposes the writes again.
        $turn = ['content' => '', 'tool_calls' => $calls];
        $this->client->withTurn($turn)->withTurn($turn);
        $messages = [['role' => 'user', 'content' => 'Change the related products of A']];
        $response = $isPanel
            ? $service->processMessageStreaming($messages, static fn () => null, null, self::ADMIN_ID)
            : $service->processMessage($messages, null, self::ADMIN_ID);
        self::assertTrue($response['pending_confirmation']);

        return $response['tool_calls'];
    }
}
