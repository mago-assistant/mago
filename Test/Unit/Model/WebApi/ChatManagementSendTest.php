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
use MagoAssistant\Mago\Service\Ai\HistoryFormatter;
use MagoAssistant\Mago\Service\Ai\ShownFormHistory;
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
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConfigRepository;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConversationPolicy;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConversationRepository;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLogger;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeUserContext;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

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

    #[Test]
    public function aShownFormAndARoundTripBeforeItGoToTheModelAsOnePairedCall(): void
    {
        $id = $this->repository->create(self::ADMIN_USER_ID, 'Old chat');
        $this->repository->addMessage($id, 'user', 'Create a mug');
        $this->repository->addMessage($id, 'assistant', 'Fill this in', [
            ['id' => 't0', 'name' => 'product_management', 'input' => ['action' => 'list_categories']],
            [
                'id' => 't1',
                'name' => 'product_management',
                'input' => ['action' => 'create_product', 'sku' => 'ABC-1'],
                'ask_fields' => ['price'],
            ],
        ]);

        $this->send('price 5', $id);

        $sent = $this->chatService->processedMessages;
        $callIds = [];
        foreach ($sent as $message) {
            foreach ($message['tool_calls'] ?? [] as $call) {
                $callIds[] = $call['id'];
            }
        }
        self::assertSame(['t1'], $callIds);
        $toolRows = array_values(array_filter($sent, static fn (array $m): bool => $m['role'] === 'tool'));
        self::assertSame('t1', $toolRows[0]['tool_call_id']);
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
            $this->chatService = new FakeChatService(static fn (array $toolCall): array => ['success' => true]),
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
            new ShownFormHistory(),
            new HistoryFormatter(new ImageAttachmentValidator(new Json()), new FakeConfigRepository())
        );
    }
}
