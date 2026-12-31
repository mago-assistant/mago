<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Controller\Adminhtml\Jobs;

use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth\Session as AuthSession;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\Controller\ResultInterface;
use Magento\User\Model\UserFactory;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Controller\Adminhtml\Jobs\Control;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductUpdateJobHandler;
use MagoAssistant\Mago\Test\Integration\Fakes\FakeAuthorization;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use MagoAssistant\Mago\Test\Integration\Model\Job\JobFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Editing a proposal decides what is saved and an undo job writes products, so both need the same
 * permissions as approving: the ones the job's changes need
 */
final class ControlTest extends TestCase
{
    private const MAY_MANAGE_JOBS = [Control::ADMIN_RESOURCE => true];
    private const MAY_CHANGE_PRODUCTS = [
        ProductUpdateJobHandler::ACL_PRODUCTS => true,
        ProductUpdateJobHandler::ACL_UPDATE_ATTRIBUTES => true,
    ];

    private JobFixture $fixture;
    private RequestInterface $request;

    protected function setUp(): void
    {
        $objectManager = MagentoObjectManager::get();
        $this->request = $objectManager->get(RequestInterface::class);
        $this->fixture = new JobFixture($objectManager->get(ResourceConnection::class), $objectManager->get(JobRepositoryInterface::class));
    }

    protected function tearDown(): void
    {
        $this->fixture->removeEverything();
        MagentoObjectManager::get()->get(AuthSession::class)->setUser(null);
        $this->request->setParams(['id' => null, 'item_id' => null, 'operation' => null, 'text' => null, 'isAjax' => null]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function operationsThatDecideWhatIsSaved(): array
    {
        return [
            'edit a proposal' => [Control::OPERATION_EDIT_ITEM],
            'undo a job' => [Control::OPERATION_REVERT],
            'approve one' => [Control::OPERATION_APPROVE_ITEM],
            'approve all' => [Control::OPERATION_APPROVE],
            'resume' => [Control::OPERATION_RESUME],
            'retry' => [Control::OPERATION_RETRY],
            'retry one product' => [Control::OPERATION_RETRY_ITEM],
        ];
    }

    #[Test]
    #[DataProvider('operationsThatDecideWhatIsSaved')]
    public function anAdminWhoMayNotChangeProductsIsRefused(string $operation): void
    {
        $jobId = $this->fixture->createJob($this->fixture->products(1), true);

        $answer = $this->post($jobId, $operation, self::MAY_MANAGE_JOBS);

        self::assertFalse($answer['success']);
        self::assertStringContainsString('needs the same permissions as making them yourself', $answer['message']);
    }

    #[Test]
    public function anAdminWhoMayChangeProductsGetsPastThePermissionCheck(): void
    {
        $jobId = $this->fixture->createJob($this->fixture->products(1), true);
        MagentoObjectManager::get()->get(AuthSession::class)->setUser(
            MagentoObjectManager::get()->get(UserFactory::class)->create()->setUserName('mago-control-test')
        );

        $answer = $this->post($jobId, Control::OPERATION_EDIT_ITEM, self::MAY_MANAGE_JOBS + self::MAY_CHANGE_PRODUCTS);

        self::assertSame(['success' => false, 'message' => 'This change has no text to edit.'], $answer);
        self::assertSame(JobStatus::Paused, MagentoObjectManager::get()->get(JobRepositoryInterface::class)->getById($jobId)?->status);
    }

    /**
     * @param array<string, bool> $allowed
     * @return array{success: bool, message: string}
     */
    private function post(int $jobId, string $operation, array $allowed): array
    {
        $objectManager = MagentoObjectManager::get();
        $this->request->setParams(['id' => $jobId, 'item_id' => 0, 'operation' => $operation, 'text' => 'My own text', 'isAjax' => 1]);
        $context = $objectManager->create(Context::class, ['authorization' => new FakeAuthorization($allowed)]);
        $result = $objectManager->create(Control::class, ['context' => $context])->execute();

        return json_decode($this->body($result), true, 512, JSON_THROW_ON_ERROR);
    }

    private function body(ResultInterface $result): string
    {
        $response = MagentoObjectManager::get()->create(HttpResponse::class);
        $result->renderResult($response);

        return (string)$response->getBody();
    }
}
