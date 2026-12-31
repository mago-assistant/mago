<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Controller\Adminhtml\Chat;

use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Json as JsonResult;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\User\Model\User;
use MagoAssistant\Mago\Api\Conversation\ConversationPolicyInterface;
use MagoAssistant\Mago\Controller\Adminhtml\Chat\Reject;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Model\Conversation\CompositePolicy;
use MagoAssistant\Mago\Model\Conversation\ConfirmRequest;
use MagoAssistant\Mago\Service\Conversation\ConfirmationClaim;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConversationPolicy;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConversationRepository;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLogger;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The backend Context, request, auth and JSON result are framework classes without an interface
 * this controller can be given instead, so they are the one place this test stubs.
 */
final class RejectTest extends TestCase
{
    private const ADMIN_USER_ID = 7;

    private FakeConversationRepository $repository;
    private int $conversationId;
    private int $messageId;

    /** @var list<array<string, mixed>> */
    private array $responses = [];

    protected function setUp(): void
    {
        $this->repository = new FakeConversationRepository();
        $this->conversationId = $this->repository->create(self::ADMIN_USER_ID);
        $this->messageId = $this->repository->addMessage(
            $this->conversationId,
            'assistant',
            'Creating the invoice.',
            [['id' => 'call_1', 'name' => 'order_manager', 'input' => ['action' => 'create_invoice']]],
            true
        );
    }

    #[Test]
    public function itRejectsAPendingProposalAndMarksItsCallsSkipped(): void
    {
        $this->controller()->execute();

        self::assertSame([['success' => true]], $this->responses);
        $toolCalls = json_decode((string)$this->repository->getMessageById($this->messageId)['tool_calls'], true);
        self::assertSame('skipped', $toolCalls[0]['status']);
    }

    #[Test]
    public function theCancelledCallKeepsAResultSoTheAiKnowsItWasCancelled(): void
    {
        $this->controller()->execute();

        $results = $this->repository->messagesWithRole($this->conversationId, 'tool');
        self::assertSame(['call_1'], array_column($results, 'tool_call_id'));
        self::assertTrue(json_decode((string)$results[0]['content'], true)['rejected_by_admin'] ?? false);
    }

    /**
     * A result stored at the end of the conversation, away from a card further up, is refused by the
     * providers on every later turn, so that card is cancelled without one.
     */
    #[Test]
    public function aCardFurtherUpIsCancelledWithoutAResultAtTheEnd(): void
    {
        $this->repository->addMessage($this->conversationId, 'user', 'Something else first');

        $this->controller()->execute();

        self::assertSame([['success' => true]], $this->responses);
        self::assertSame([], $this->repository->messagesWithRole($this->conversationId, 'tool'));
    }

    #[Test]
    public function aCallNumberedZeroKeepsItsResultToo(): void
    {
        $this->messageId = $this->repository->addMessage(
            $this->conversationId,
            'assistant',
            'Creating the invoice.',
            [['id' => '0', 'name' => 'order_manager', 'input' => ['action' => 'create_invoice']]],
            true
        );

        $this->controller()->execute();

        self::assertSame(['0'], array_map('strval', array_column(
            $this->repository->messagesWithRole($this->conversationId, 'tool'),
            'tool_call_id'
        )));
    }

    #[Test]
    public function itAnswersAlreadyHandledWhenTheProposalWasRejectedBefore(): void
    {
        $this->controller()->execute();

        $this->controller()->execute();

        self::assertStringContainsString('already been handled', (string)($this->responses[1]['error'] ?? ''));
        self::assertCount(1, array_filter(
            $this->repository->messagesWithRole($this->conversationId, 'assistant'),
            static fn (array $message): bool => str_contains((string)$message['content'], 'rejected')
        ));
    }

    #[Test]
    public function itAnswersAlreadyHandledWhenTheProposalWasConfirmedBefore(): void
    {
        ($this->confirmationClaim())->claimToConfirm(new ConfirmRequest($this->messageId, true, null), self::ADMIN_USER_ID);

        $this->controller()->execute();

        self::assertStringContainsString('already been handled', (string)($this->responses[0]['error'] ?? ''));
    }

    #[Test]
    public function itRefusesToRejectInAFrozenConversationAndLeavesTheCardPending(): void
    {
        $policy = new FakeConversationPolicy(frozen: [$this->conversationId], message: 'This chat is archived.');

        $this->controller($policy)->execute();

        self::assertSame([['error' => 'This chat is archived.']], $this->responses);
        self::assertSame(1, $this->repository->getMessageById($this->messageId)['pending_confirmation']);
        // Only the proposal itself: no "rejected" note was added
        self::assertCount(1, $this->repository->messagesWithRole($this->conversationId, 'assistant'));
    }

    private function confirmationClaim(ConversationPolicyInterface ...$policies): ConfirmationClaim
    {
        return new ConfirmationClaim($this->repository, new Json(), new CompositePolicy($policies));
    }

    private function controller(ConversationPolicyInterface ...$policies): Reject
    {
        $request = $this->createStub(Http::class);
        $request->method('getContent')->willReturn((string)json_encode(['message_id' => $this->messageId]));

        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::ADMIN_USER_ID);
        $auth = $this->createStub(Auth::class);
        $auth->method('getUser')->willReturn($user);

        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getAuth')->willReturn($auth);

        $result = $this->createStub(JsonResult::class);
        $result->method('setData')->willReturnCallback(function (array $data) use (&$result) {
            $this->responses[] = $data;
            return $result;
        });
        $jsonFactory = $this->createStub(JsonFactory::class);
        $jsonFactory->method('create')->willReturn($result);

        return new Reject(
            $context,
            $this->repository,
            $jsonFactory,
            new Json(),
            new ErrorReporter(new ErrorLogger(new FakeLogger(), new Json()), new PiiHeuristic()),
            $this->createStub(FormKey::class),
            $this->confirmationClaim(...$policies),
            new \MagoAssistant\Mago\Service\Conversation\ToolHistoryWriter($this->repository)
        );
    }
}
