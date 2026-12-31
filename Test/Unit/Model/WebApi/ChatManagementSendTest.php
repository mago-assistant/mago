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
use MagoAssistant\Mago\Service\Ai\ChatService;
use MagoAssistant\Mago\Service\Conversation\ReplayHistory;
use MagoAssistant\Mago\Service\Conversation\ToolHistoryWriter;

/**
 * Sending a message through the REST API.
 */
final class ChatManagementSendTest extends TestCase
{
    private const ADMIN_USER_ID = 7;

    private FakeConversationRepository $repository;
    private FakeChatService $chatService;

    protected function setUp(): void
    {
        $this->repository = new FakeConversationRepository();
        $this->chatService = new FakeChatService(static fn (array $toolCall): array => ['success' => true]);
    }

    #[Test]
    public function theReadsOfATurnAreStoredWithTheirResultsAndGoBackToTheAi(): void
    {
        $this->chatService->response = ['content' => 'Two pages.', 'tool_calls' => [], 'stored_reads' => [
            'tool_calls' => [['id' => 'read_1', 'name' => 'cms_data', 'input' => [], ChatService::STORED_READ => true]],
            'results' => ['read_1' => '{"count":2}'],
        ]];
        $id = $this->send('How many pages?')['conversation_id'];

        $this->send('And which ones?', $id);

        self::assertSame(['user', 'assistant', 'tool', 'assistant', 'user', 'assistant', 'tool', 'assistant'], array_column($this->repository->getMessages($id), 'role'));
        $replayed = $this->chatService->receivedMessages[1];
        self::assertSame('read_1', $replayed[1]['tool_calls'][0]['id'] ?? null);
        self::assertSame(['role' => 'tool', 'content' => '{"count":2}', 'tool_call_id' => 'read_1'], $replayed[2]);
    }

    #[Test]
    public function aCallWithoutItsResultIsNotSentToTheAi(): void
    {
        $id = $this->repository->create(self::ADMIN_USER_ID, 'Old chat');
        $this->repository->addMessage($id, 'user', 'Delete page 3');
        $this->repository->addMessage($id, 'assistant', '', [['id' => 'write_1', 'name' => 'cms_data', 'input' => []]]);

        $this->send('Never mind', $id);

        self::assertSame(['user', 'user'], array_column($this->chatService->receivedMessages[0], 'role'));
    }

    #[Test]
    public function itStartsANewConversationWithTheMessageAndTheAnswer(): void
    {
        $response = $this->send('Hello');

        self::assertSame(1, $response['conversation_id']);
        self::assertSame(['user', 'assistant'], array_column($this->repository->getMessages(1), 'role'));
    }

    #[Test]
    public function itAddsTheMessageToAnExistingConversation(): void
    {
        $id = $this->repository->create(self::ADMIN_USER_ID, 'Old chat');

        $response = $this->send('Hello again', $id);

        self::assertSame($id, $response['conversation_id']);
        self::assertSame(['user', 'assistant'], array_column($this->repository->getMessages($id), 'role'));
        self::assertSame('Old chat', $this->repository->getById($id)['title']);
    }

    #[Test]
    public function itRefusesAMessageForAConversationAPolicyFreezesAndWritesNothing(): void
    {
        $id = $this->repository->create(self::ADMIN_USER_ID, 'Old chat');
        $this->repository->addMessage($id, 'user', 'First question');
        $policy = new FakeConversationPolicy(frozen: [$id], message: 'This chat is archived.');

        $response = $this->send('Hello again', $id, $policy);

        self::assertSame(['error' => 'This chat is archived.'], $response);
        self::assertSame(['First question'], array_column($this->repository->getMessages($id), 'content'));
        self::assertSame('Old chat', $this->repository->getById($id)['title']);
    }

    #[Test]
    public function itStillStartsANewConversationWhenAPolicyFreezesOthers(): void
    {
        $response = $this->send('Hello', null, new FakeConversationPolicy(frozen: [1, 2, 3]));

        self::assertArrayNotHasKey('error', $response);
    }

    /**
     * @return array<string, mixed>
     */
    private function send(string $message, ?int $conversationId = null, ConversationPolicyInterface ...$policies): array
    {
        return json_decode(
            $this->chatManagement(...$policies)->sendMessage($message, $conversationId),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    private function chatManagement(ConversationPolicyInterface ...$policies): ChatManagement
    {
        $vault = new ConversationVault();

        return new ChatManagement(
            $this->chatService,
            $this->repository,
            new FakeUserContext(self::ADMIN_USER_ID),
            new Json(),
            new ErrorReporter(new ErrorLogger(new FakeLogger(), new Json()), new PiiHeuristic()),
            new PrivacyService(new PrivacyFilter($vault, new PiiHeuristic()), $vault, new PiiHeuristic()),
            new ConfirmationClaim($this->repository, new Json(), new CompositePolicy($policies)),
            new ListedConversations($this->repository, new CompositePolicy($policies)),
            new CompositePolicy($policies),
            new ProposalSuperseder($this->repository, new Json()),
            new ImageAttachmentValidator(new Json()),
            new ToolHistoryWriter($this->repository),
            new ReplayHistory()
        );
    }
}
