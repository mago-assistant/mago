<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Controller\Adminhtml\Chat;

use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth;
use Magento\Framework\Controller\Result\Json as JsonResult;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\User\Model\User;
use MagoAssistant\Mago\Api\Conversation\ConversationPolicyInterface;
use MagoAssistant\Mago\Controller\Adminhtml\Chat\History;
use MagoAssistant\Mago\Model\Conversation\CompositePolicy;
use MagoAssistant\Mago\Service\Conversation\ListedConversations;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConversationPolicy;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConversationRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The conversation list in the panel's history view.
 */
final class HistoryTest extends TestCase
{
    private const ADMIN_USER_ID = 7;

    private FakeConversationRepository $repository;

    /** @var array<int, array<string, mixed>> */
    private array $responses = [];

    protected function setUp(): void
    {
        $this->repository = new FakeConversationRepository();
        $this->repository->create(self::ADMIN_USER_ID, 'First');
        $this->repository->create(self::ADMIN_USER_ID, 'Second');
        $this->repository->create(8, 'Someone else');
        $this->repository->create(self::ADMIN_USER_ID, 'Third');
    }

    #[Test]
    public function itListsTheConversationsOfTheAdminUserWithTheirRows(): void
    {
        $this->controller(self::ADMIN_USER_ID)->execute();

        self::assertSame([[
            'conversations' => [
                ['entity_id' => 1, 'admin_user_id' => self::ADMIN_USER_ID, 'title' => 'First'],
                ['entity_id' => 2, 'admin_user_id' => self::ADMIN_USER_ID, 'title' => 'Second'],
                ['entity_id' => 4, 'admin_user_id' => self::ADMIN_USER_ID, 'title' => 'Third'],
            ],
        ]], $this->responses);
    }

    #[Test]
    public function itListsNothingWithoutAnAdminUser(): void
    {
        $this->controller(null)->execute();

        self::assertSame([['conversations' => []]], $this->responses);
    }

    #[Test]
    public function itLeavesOutWhatAPolicyHides(): void
    {
        $this->controller(self::ADMIN_USER_ID, new FakeConversationPolicy(hidden: [2]))->execute();

        self::assertSame([1, 4], array_column($this->responses[0]['conversations'], 'entity_id'));
    }

    private function controller(?int $adminUserId, ConversationPolicyInterface ...$policies): History
    {
        $auth = $this->createStub(Auth::class);
        if ($adminUserId !== null) {
            $user = $this->createStub(User::class);
            $user->method('getId')->willReturn($adminUserId);
            $auth->method('getUser')->willReturn($user);
        }

        $context = $this->createStub(Context::class);
        $context->method('getAuth')->willReturn($auth);

        $result = $this->createStub(JsonResult::class);
        $result->method('setData')->willReturnCallback(function (array $data) use (&$result) {
            $this->responses[] = $data;
            return $result;
        });
        $jsonFactory = $this->createStub(JsonFactory::class);
        $jsonFactory->method('create')->willReturn($result);

        return new History(
            $context,
            new ListedConversations($this->repository, new CompositePolicy($policies)),
            $jsonFactory
        );
    }
}
