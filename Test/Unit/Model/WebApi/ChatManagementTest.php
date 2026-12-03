<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Model\WebApi;

use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Model\WebApi\ChatManagement;
use MagoAssistant\Mago\Service\Conversation\ConfirmationClaim;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Privacy\ConversationVault;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeChatService;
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
            new ConfirmationClaim($this->repository, new Json())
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
