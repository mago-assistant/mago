<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Model\WebApi;

use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\Conversation\ConversationPolicyInterface;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Model\Conversation\CompositePolicy;
use MagoAssistant\Mago\Model\WebApi\ChatManagement;
use MagoAssistant\Mago\Service\Conversation\ConfirmationClaim;
use MagoAssistant\Mago\Service\Conversation\ListedConversations;
use MagoAssistant\Mago\Service\Conversation\ProposalSuperseder;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Media\ImageAttachmentValidator;
use MagoAssistant\Mago\Service\Privacy\ConversationVault;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeChatService;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConversationPolicy;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConversationRepository;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLogger;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeUserContext;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ChatManagementTest extends TestCase
{
    private const ADMIN_USER_ID = 7;

    private FakeConversationRepository $repository;
    private FakeChatService $chatService;
    private ChatManagement $chatManagement;
    private ConversationVault $vault;
    private int $conversationId;
    private int $messageId;

    protected function setUp(): void
    {
        $this->repository = new FakeConversationRepository();
        $this->chatService = new FakeChatService(static fn (array $toolCall): array => ['success' => true]);
        $vault = $this->vault = new ConversationVault();
        $this->chatManagement = new ChatManagement(
            $this->chatService,
            $this->repository,
            new FakeUserContext(self::ADMIN_USER_ID),
            new Json(),
            new ErrorReporter(new ErrorLogger(new FakeLogger(), new Json()), new PiiHeuristic()),
            new PrivacyService(new PrivacyFilter($vault, new PiiHeuristic()), $vault, new PiiHeuristic()),
            new ConfirmationClaim($this->repository, new Json(), new CompositePolicy()),
            new ListedConversations($this->repository, new CompositePolicy()),
            new CompositePolicy(),
            new ProposalSuperseder($this->repository, new Json()),
            new ImageAttachmentValidator(new Json())
        );
        $this->conversationId = $this->repository->create(self::ADMIN_USER_ID);
        $this->messageId = $this->repository->addMessage(
            $this->conversationId,
            'assistant',
            'Creating the coupon.',
            [['id' => 'call_1', 'name' => 'coupon_manager', 'input' => ['action' => 'create_rule']]],
            true
        );
    }

    /**
     * The caller reads the proposed write with real values, in the input and in the calls a tool
     * previews for it alike; the canonical copy keeps the tokens.
     */
    #[Test]
    public function aProposedWriteIsDisplayedWithRealValuesInItsPreviewedCalls(): void
    {
        $email = $this->vault->tokenise('jan@example.com', 'email');
        $this->chatService->response = [
            'content' => '',
            'pending_confirmation' => true,
            'tool_calls' => [[
                'id' => 'call_9',
                'name' => 'notes',
                'input' => ['to' => $email],
                'calls' => [['method' => 'POST', 'path' => '/V1/notes', 'body' => ['note' => ['to' => $email]]]],
            ]],
        ];

        $answer = $this->decode($this->chatManagement->sendMessage('Add the note', $this->conversationId));

        self::assertSame('jan@example.com', $answer['tool_calls_display'][0]['input']['to']);
        self::assertSame('jan@example.com', $answer['tool_calls_display'][0]['calls'][0]['body']['note']['to']);
        self::assertSame($email, $answer['tool_calls'][0]['calls'][0]['body']['note']['to']);
    }

    #[Test]
    public function itRunsTheConfirmedWriteOnce(): void
    {
        $response = $this->decode($this->chatManagement->confirmAction($this->messageId));

        self::assertTrue($response['success'] ?? false);
        self::assertSame([['action' => 'create_rule']], $this->chatService->inputs());
    }

    #[Test]
    public function itRunsNothingForAWriteThatNeedsTheAcknowledgementWithoutIt(): void
    {
        $messageId = $this->irreversibleProposal();

        $response = $this->decode($this->chatManagement->confirmAction($messageId));

        self::assertStringContainsString('understand what it changes', (string)($response['error'] ?? ''));
        self::assertSame([], $this->chatService->toolCalls);
    }

    #[Test]
    public function itRunsAWriteThatNeedsTheAcknowledgementOnceAcknowledged(): void
    {
        $messageId = $this->irreversibleProposal();

        $this->chatManagement->confirmAction($messageId, true);

        self::assertCount(1, $this->chatService->toolCalls);
    }

    #[Test]
    public function itRunsNothingWhenTheSameProposalIsConfirmedAgain(): void
    {
        $this->chatManagement->confirmAction($this->messageId);

        $response = $this->decode($this->chatManagement->confirmAction($this->messageId));

        self::assertStringContainsString('already been handled', (string)($response['error'] ?? ''));
        self::assertCount(1, $this->chatService->toolCalls);
        self::assertCount(1, $this->repository->messagesWithRole($this->conversationId, 'tool'));
    }

    #[Test]
    public function itRunsNothingForAProposalOlderThanAnHour(): void
    {
        $this->repository->ageMessage($this->messageId, ConfirmationClaim::MAX_AGE_SECONDS + 1);

        $response = $this->decode($this->chatManagement->confirmAction($this->messageId));

        self::assertStringContainsString('more than an hour ago', (string)($response['error'] ?? ''));
        self::assertSame([], $this->chatService->toolCalls);
    }

    #[Test]
    public function itDoesNotRejectAProposalThatAlreadyRan(): void
    {
        $this->chatManagement->confirmAction($this->messageId);

        $response = $this->decode($this->chatManagement->rejectAction($this->messageId));

        self::assertStringContainsString('already been handled', (string)($response['error'] ?? ''));
        self::assertSame([], array_filter(
            $this->repository->messagesWithRole($this->conversationId, 'assistant'),
            static fn (array $message): bool => str_contains((string)$message['content'], 'rejected')
        ));
    }

    #[Test]
    public function itRunsNothingOnceTheProposalWasRejected(): void
    {
        $this->chatManagement->rejectAction($this->messageId);

        $response = $this->decode($this->chatManagement->confirmAction($this->messageId));

        self::assertStringContainsString('already been handled', (string)($response['error'] ?? ''));
        self::assertSame([], $this->chatService->toolCalls);
    }

    #[Test]
    public function itRunsNothingAndKeepsTheCardPendingInAFrozenConversation(): void
    {
        $this->chatManagement = $this->chatManagementWith(
            new FakeConversationPolicy(frozen: [$this->conversationId], message: 'This chat is archived.')
        );

        $confirmed = $this->decode($this->chatManagement->confirmAction($this->messageId));
        $rejected = $this->decode($this->chatManagement->rejectAction($this->messageId));

        self::assertSame(['error' => 'This chat is archived.'], $confirmed);
        self::assertSame(['error' => 'This chat is archived.'], $rejected);
        self::assertSame([], $this->chatService->toolCalls);
        self::assertSame(1, $this->repository->getMessageById($this->messageId)['pending_confirmation']);
    }

    private function chatManagementWith(ConversationPolicyInterface $policy): ChatManagement
    {
        $vault = new ConversationVault();

        return new ChatManagement(
            $this->chatService,
            $this->repository,
            new FakeUserContext(self::ADMIN_USER_ID),
            new Json(),
            new ErrorReporter(new ErrorLogger(new FakeLogger(), new Json()), new PiiHeuristic()),
            new PrivacyService(new PrivacyFilter($vault, new PiiHeuristic()), $vault, new PiiHeuristic()),
            new ConfirmationClaim($this->repository, new Json(), new CompositePolicy([$policy])),
            new ListedConversations($this->repository, new CompositePolicy([$policy])),
            new CompositePolicy([$policy]),
            new ProposalSuperseder($this->repository, new Json()),
            new ImageAttachmentValidator(new Json())
        );
    }

    /**
     * Issue #332: REST had no selection, so "confirm" ran every action of a multi-call proposal
     */
    #[Test]
    public function itRefusesAMultiCallProposalWithoutTheTickedIds(): void
    {
        $messageId = $this->twoCallProposal();

        $response = $this->decode($this->chatManagement->confirmAction($messageId));

        self::assertStringContainsString('tool_call_ids', (string)($response['error'] ?? ''));
        self::assertSame([], $this->chatService->toolCalls);
        self::assertSame(1, $this->repository->getMessageById($messageId)['pending_confirmation']);
    }

    /**
     * #332 review: toolCallIds [] claimed the proposal, skipped everything and reported success
     */
    #[Test]
    public function itRefusesAnEmptySelectionAndLeavesTheProposalPending(): void
    {
        $messageId = $this->twoCallProposal();

        $response = $this->decode($this->chatManagement->confirmAction($messageId, false, []));

        self::assertStringContainsString('tool_call_ids', (string)($response['error'] ?? ''));
        self::assertSame([], $this->chatService->toolCalls);
        self::assertSame(1, $this->repository->getMessageById($messageId)['pending_confirmation']);
    }

    #[Test]
    public function itRefusesASelectionWithATypoAndLeavesTheProposalPending(): void
    {
        $messageId = $this->twoCallProposal();

        $response = $this->decode($this->chatManagement->confirmAction($messageId, false, ['call_a', 'nope']));

        self::assertStringContainsString('tool_call_ids', (string)($response['error'] ?? ''));
        self::assertSame([], $this->chatService->toolCalls);
        self::assertSame(1, $this->repository->getMessageById($messageId)['pending_confirmation']);
    }

    #[Test]
    public function itRunsOnlyTheTickedCallsOfAMultiCallProposal(): void
    {
        $messageId = $this->twoCallProposal();

        $this->chatManagement->confirmAction($messageId, false, ['call_b']);

        self::assertSame(['call_b'], array_column($this->chatService->toolCalls, 'id'));
    }

    #[Test]
    public function itSupersedesTheOpenProposalWhenANewMessageArrives(): void
    {
        $this->chatManagement->sendMessage('Something else instead.', $this->conversationId);

        $proposal = $this->repository->getMessageById($this->messageId);
        self::assertSame(0, $proposal['pending_confirmation']);
        self::assertStringContainsString('superseded', (string)$proposal['tool_calls']);
    }

    /**
     * Issue #502: the provider refused every answer after a confirmed write, as its result named no call
     */
    #[Test]
    public function theResultOfAConfirmedWriteNamesTheCallItAnswers(): void
    {
        $this->chatManagement->confirmAction($this->messageId);

        [$proposal, $result] = $this->chatService->messages;
        self::assertSame(['call_1'], array_column($proposal['tool_calls'], 'id'));
        self::assertSame(['tool', 'call_1'], [$result['role'], $result['tool_call_id'] ?? null]);
    }

    /**
     * Issue #502: the same happened when a new message moved past an open proposal
     */
    #[Test]
    public function theSkippedResultOfAnUnansweredProposalNamesItsCall(): void
    {
        $this->chatManagement->sendMessage('Something else instead.', $this->conversationId);

        self::assertSame(['assistant', 'tool', 'user'], array_column($this->chatService->messages, 'role'));
        self::assertSame('call_1', $this->chatService->messages[1]['tool_call_id'] ?? null);
    }

    /**
     * Issue #502: OpenAI models refuse a call without a result, and a rejected proposal has none
     */
    #[Test]
    public function aRejectedProposalKeepsItsTextButNotItsCalls(): void
    {
        $this->chatManagement->rejectAction($this->messageId);

        $this->chatManagement->sendMessage('Something else instead.', $this->conversationId);

        self::assertSame('Creating the coupon.', $this->chatService->messages[0]['content']);
        self::assertSame([], array_column($this->chatService->messages, 'tool_calls'));
    }

    #[Test]
    public function aRejectedProposalWithoutTextIsLeftOut(): void
    {
        $messageId = $this->repository->addMessage($this->conversationId, 'assistant', '', [
            ['id' => 'call_2', 'name' => 'cache_manager', 'input' => ['action' => 'flush']],
        ], true);
        $this->chatManagement->rejectAction($messageId);

        $this->chatManagement->sendMessage('Something else instead.', $this->conversationId);

        self::assertNotContains('', array_column($this->chatService->messages, 'content'));
    }

    /**
     * Issue #502: the AI proposed the next change after a confirmed one, and the caller got an
     * empty answer with nothing to confirm
     */
    #[Test]
    public function aChangeProposedAfterAConfirmedOneCanBeConfirmedToo(): void
    {
        $email = $this->vault->tokenise('jan@example.com', 'email');
        $next = ['id' => 'call_2', 'name' => 'notes', 'input' => ['to' => $email], 'caution' => true];
        $this->chatService->response = ['content' => '', 'tool_calls' => [$next], 'pending_confirmation' => true];

        $first = $this->decode($this->chatManagement->confirmAction($this->messageId));

        self::assertTrue($first['pending_confirmation'] ?? null);
        self::assertSame([$next], $first['tool_calls']);
        self::assertSame('jan@example.com', $first['tool_calls_display'][0]['input']['to']);

        $this->chatService->response = ['content' => 'Both are done.', 'tool_calls' => []];
        $refused = $this->decode($this->chatManagement->confirmAction($first['message_id']));
        $second = $this->decode($this->chatManagement->confirmAction($first['message_id'], true));

        self::assertStringContainsString('understand what it changes', (string)($refused['error'] ?? ''));
        self::assertSame([['action' => 'create_rule'], ['to' => $email]], $this->chatService->inputs());
        self::assertSame(['call_1', 'call_2'], array_column($this->chatService->messages, 'tool_call_id'));
        self::assertSame('Both are done.', $second['content']);
        self::assertFalse($second['pending_confirmation']);
    }

    #[Test]
    public function aResultDoesNotAnswerAnotherTurnWithTheSameCallId(): void
    {
        $id = $this->repository->create(self::ADMIN_USER_ID);
        $call = ['id' => '0', 'name' => 'cache_manager', 'input' => ['action' => 'flush']];
        $this->repository->addMessage($id, 'assistant', 'Not this time.', [$call]);
        $this->repository->addMessage($id, 'user', 'Now clear it.');
        $this->repository->addMessage($id, 'assistant', '', [$call]);
        $this->repository->addMessage($id, 'tool', 'Cleared.', null, false, '0');
        $this->repository->addMessage($id, 'assistant', '', [$call]);

        $this->chatManagement->sendMessage('What ran?', $id);

        $messages = $this->chatService->messages;
        self::assertSame(['assistant', 'user', 'assistant', 'tool', 'user'], array_column($messages, 'role'));
        self::assertSame(['role' => 'assistant', 'content' => 'Not this time.'], $messages[0]);
        self::assertSame([[$call]], array_column($messages, 'tool_calls'));
        self::assertSame('0', $messages[3]['tool_call_id']);
    }

    #[Test]
    public function repeatedCallIdsAreUniqueOnlyInTheReplayedConversation(): void
    {
        $id = $this->repository->create(self::ADMIN_USER_ID);
        // A provider can also supply an ID in the range we use for replacements.
        foreach (['cache_manager' => '0', 'config_reader' => 'replay_1', 'config_writer' => '0'] as $name => $callId) {
            $this->repository->addMessage($id, 'user', 'Run ' . $name);
            $this->repository->addMessage($id, 'assistant', '', [['id' => $callId, 'name' => $name]]);
            $this->repository->addMessage($id, 'tool', $name . ' done.', null, false, $callId);
        }
        $stored = $this->repository->getMessages($id);

        $this->chatManagement->sendMessage('What ran?', $id);

        $messages = $this->chatService->messages;
        $calls = array_merge(...array_column($messages, 'tool_calls'));
        $ids = array_column($calls, 'id');
        self::assertCount(3, array_unique($ids));
        self::assertSame(['cache_manager', 'config_reader', 'config_writer'], array_column($calls, 'name'));
        self::assertSame($ids, array_column($messages, 'tool_call_id'));
        self::assertSame('config_writer done.', $messages[8]['content']);
        self::assertSame($stored, array_slice($this->repository->getMessages($id), 0, count($stored)));
    }

    #[Test]
    public function anIncompleteBatchKeepsOnlyMatchedPairs(): void
    {
        $id = $this->repository->create(self::ADMIN_USER_ID);
        $this->repository->addMessage($id, 'assistant', '', [
            ['id' => 'a', 'name' => 'cache_manager'],
            ['id' => 'b', 'name' => 'config_writer'],
        ]);
        $this->repository->addMessage($id, 'tool', 'Saved.', null, false, 'b');
        $this->repository->addMessage($id, 'tool', 'Unmatched.', null, false, 'c');

        $this->chatManagement->sendMessage('What ran?', $id);

        $messages = $this->chatService->messages;
        self::assertSame(['assistant', 'tool', 'user'], array_column($messages, 'role'));
        self::assertSame(['b'], array_column($messages[0]['tool_calls'], 'id'));
        self::assertSame('b', $messages[1]['tool_call_id']);
        self::assertSame('Saved.', $messages[1]['content']);
    }

    private function twoCallProposal(): int
    {
        return $this->repository->addMessage(
            $this->conversationId,
            'assistant',
            'Two blocks to enable.',
            [
                ['id' => 'call_a', 'name' => 'cms_data', 'input' => ['action' => 'update_block', 'identifier' => 'promo_a']],
                ['id' => 'call_b', 'name' => 'cms_data', 'input' => ['action' => 'update_block', 'identifier' => 'promo_b']],
            ],
            true
        );
    }

    /**
     * PR #347 review: impact lines are stored concealed to vault tokens, but a REST caller
     * rebuilding a confirmation card from getConversation has no token map, so the lines must come
     * back rehydrated, like main returned them. The input stays tokenised: it is the canonical
     * copy a confirm re-reads from the store.
     */
    #[Test]
    public function getConversationRehydratesTheStoredImpactLinesOfAPendingProposal(): void
    {
        $token = $this->vault->tokenise('000000549', 'order');
        $this->repository->addMessage($this->conversationId, 'assistant', '', [[
            'id' => 'call_3',
            'name' => 'order_manager',
            'input' => ['action' => 'cancel', 'order_number' => $token],
            'irreversible' => true,
            'impacts' => ['Order #' . $token . ' is canceled and cannot be reopened.'],
        ]], true);

        $toolCalls = $this->pendingToolCallsOf($this->decode(
            $this->chatManagement->getConversation($this->conversationId)
        ));

        self::assertSame(
            ['Order #000000549 is canceled and cannot be reopened.'],
            $toolCalls[0]['impacts']
        );
        self::assertSame($token, $toolCalls[0]['input']['order_number']);
    }

    #[Test]
    public function getConversationRehydratesTheStatusLineOfAStoredCall(): void
    {
        $token = $this->vault->tokenise('000000549', 'order');
        $this->repository->addMessage($this->conversationId, 'assistant', '', [[
            'id' => 'call_6',
            'name' => 'order_manager',
            'input' => ['action' => 'get_document', 'document_number' => $token],
            'status' => 'done',
            'status_message' => 'Looking up order ' . $token . '...',
            'status_done_message' => 'Looked up order ' . $token,
        ]], true);

        $toolCalls = $this->pendingToolCallsOf($this->decode(
            $this->chatManagement->getConversation($this->conversationId)
        ));

        self::assertSame('Looked up order 000000549', $toolCalls[0]['status_done_message']);
        self::assertSame($token, $toolCalls[0]['input']['document_number']);
    }

    /**
     * The calls a tool previewed for the card are stored with their tokens, like the impact lines,
     * and come back with real values for the same reason. The input stays the canonical copy.
     */
    #[Test]
    public function getConversationRehydratesTheStoredCallsOfAPendingProposal(): void
    {
        $token = $this->vault->tokenise('jan@example.com', 'email');
        $code = $this->vault->tokenise('a b/c', 'order');
        $this->repository->addMessage($this->conversationId, 'assistant', '', [[
            'id' => 'call_5',
            'name' => 'notes',
            'input' => ['action' => 'add', 'to' => $token],
            'calls' => [[
                'method' => 'POST',
                'path' => '/V1/notes/' . $code . '/items',
                'body' => ['note' => ['to' => $token, 'code' => $code]],
            ]],
        ]], true);

        $toolCalls = $this->pendingToolCallsOf($this->decode(
            $this->chatManagement->getConversation($this->conversationId)
        ));

        self::assertSame('jan@example.com', $toolCalls[0]['calls'][0]['body']['note']['to']);
        self::assertSame('a b/c', $toolCalls[0]['calls'][0]['body']['note']['code']);
        self::assertSame(
            '/V1/notes/a%20b%2Fc/items',
            $toolCalls[0]['calls'][0]['path'],
            'in the route the value is encoded, as the call sends it'
        );
        self::assertSame($token, $toolCalls[0]['input']['to']);
    }

    #[Test]
    public function getConversationShowsANeutralLabelForAnImpactTokenTheVaultCannotResolve(): void
    {
        $this->repository->addMessage($this->conversationId, 'assistant', '', [[
            'id' => 'call_4',
            'name' => 'order_manager',
            'input' => ['action' => 'cancel', 'order_number' => 'mago://order_9'],
            'irreversible' => true,
            'impacts' => ['Order #mago://order_9 is canceled and cannot be reopened.'],
        ]], true);

        $toolCalls = $this->pendingToolCallsOf($this->decode(
            $this->chatManagement->getConversation($this->conversationId)
        ));

        self::assertSame(
            ['Order #[earlier record] is canceled and cannot be reopened.'],
            $toolCalls[0]['impacts']
        );
    }

    /**
     * The tool calls of the newest pending message, decoded from the JSON string shape the
     * endpoint returns them in.
     *
     * @param array<string, mixed> $response
     * @return array<int, array<string, mixed>>
     */
    private function pendingToolCallsOf(array $response): array
    {
        $pending = array_values(array_filter(
            (array)($response['messages'] ?? []),
            static fn (array $message): bool => (int)($message['pending_confirmation'] ?? 0) === 1
                && is_string($message['tool_calls'] ?? null)
        ));

        self::assertNotSame([], $pending, 'the conversation holds no pending row with tool calls');

        return (array)json_decode((string)end($pending)['tool_calls'], true);
    }

    private function irreversibleProposal(): int
    {
        return $this->repository->addMessage(
            $this->conversationId,
            'assistant',
            'Refunding the order.',
            [[
                'id' => 'call_2',
                'name' => 'order_manager',
                'input' => ['action' => 'create_creditmemo'],
                'irreversible' => true,
            ]],
            true
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $json): array
    {
        return (array)json_decode($json, true);
    }
}
