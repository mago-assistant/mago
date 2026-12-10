<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Controller\Adminhtml\Skills;

use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Backend\Model\View\Result\RedirectFactory;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\Tool\ToolInterface;
use MagoAssistant\Mago\Controller\Adminhtml\Skills\SavePermissions;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Service\Skills\SwitchOnCheck;
use MagoAssistant\Mago\Service\Tool\Verify\ToolCheck;
use MagoAssistant\Mago\Service\Tool\Verify\ToolVerifier;
use MagoAssistant\Mago\Service\Tool\ToolRegistry;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLogger;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeOptInTool;
use MagoAssistant\Mago\Test\Unit\Fakes\FakePermissionChecker;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class SavePermissionsTest extends TestCase
{
    private AdapterInterface&MockObject $connection;
    private ManagerInterface&MockObject $messages;
    private ToolRegistry&MockObject $toolRegistry;

    /** @var ToolCheck[] What verify says about the tool being saved */
    private array $checks = [];

    private int $inspections = 0;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->messages = $this->createMock(ManagerInterface::class);
        $this->toolRegistry = $this->createMock(ToolRegistry::class);
    }

    #[Test]
    public function aNameNoToolCarriesIsNotStored(): void
    {
        $this->toolRegistry->method('getToolByName')->willReturn(null);
        $this->connection->expects(self::never())->method('insertOnDuplicate');
        $this->messages->expects(self::once())->method('addErrorMessage');

        $this->controller('made_up_tool')->execute();
    }

    #[Test]
    public function aRegisteredSkillIsStored(): void
    {
        $this->toolRegistry->method('getToolByName')->with('cms_data')
            ->willReturn($this->createMock(ToolInterface::class));
        $this->connection->expects(self::once())->method('insertOnDuplicate')
            ->with('mago_skill_permission', ['admin_user_id' => 3, 'skill_name' => 'cms_data', 'permission' => 'read']);

        $this->controller('cms_data')->execute();
    }

    /**
     * The first grant on a tool from another module is what switches it on. Without the notice
     * confirmed the request stores nothing, so the form cannot be skipped with a bare POST.
     */
    #[Test]
    public function theFirstGrantOnAToolFromAnotherModuleNeedsTheNoticeConfirmed(): void
    {
        $this->toolRegistry->method('getToolByName')->willReturn(new FakeOptInTool('rma', ['search'], ['search']));
        $this->connection->expects(self::never())->method('insertOnDuplicate');
        $this->connection->expects(self::never())->method('delete');
        $this->messages->expects(self::once())->method('addErrorMessage')->with(self::callback(
            static fn ($phrase): bool => str_contains((string)$phrase, 'Vendor_Returns')
                && str_contains((string)$phrase, 'not verified by Mago')
                && str_contains((string)$phrase, 'was not switched on')
        ));
        $this->messages->expects(self::never())->method('addSuccessMessage');

        $this->controller('rma')->execute();
    }

    #[Test]
    public function theFirstGrantIsStoredWithTheNoticeConfirmed(): void
    {
        $this->toolRegistry->method('getToolByName')->willReturn(new FakeOptInTool('rma', ['search'], ['search']));
        $this->connection->expects(self::once())->method('insertOnDuplicate')
            ->with('mago_skill_permission', ['admin_user_id' => 3, 'skill_name' => 'rma', 'permission' => 'read']);

        $this->controller('rma', [3 => 'read'], '1')->execute();
    }

    /**
     * Only "1" is the ticked box; anything else a request can carry is not a confirmation.
     */
    #[Test]
    public function anythingButTheTickedBoxIsNotAConfirmation(): void
    {
        $this->toolRegistry->method('getToolByName')->willReturn(new FakeOptInTool('rma', ['search'], ['search']));
        $this->connection->expects(self::never())->method('insertOnDuplicate');
        $this->messages->expects(self::exactly(6))->method('addErrorMessage');
        $this->messages->expects(self::never())->method('addSuccessMessage');

        foreach (['0', '', 'yes', 1, true, ['1']] as $acknowledged) {
            $this->controller('rma', [3 => 'write'], $acknowledged)->execute();
        }
    }

    /**
     * The form posts every user's row. Users who only keep what they have do not make the request a
     * grant: with the tool failing verify, taking it from one user must go through while the other
     * keeps it. The first version refused the whole save here.
     */
    #[Test]
    public function aFailingToolIsTakenFromOneUserWhileAnotherKeepsIt(): void
    {
        $this->checks = [ToolCheck::failure('Step "main" matches no route')];
        $this->toolRegistry->method('getToolByName')->willReturn(new FakeOptInTool('rma', ['search'], ['search']));
        $stored = (new FakePermissionChecker())->withRow(3, 'rma', 'read')->withRow(4, 'rma', 'write');
        $this->connection->expects(self::once())->method('delete')
            ->with('mago_skill_permission', ['admin_user_id = ?' => 3, 'skill_name = ?' => 'rma']);
        $this->connection->expects(self::once())->method('insertOnDuplicate')
            ->with('mago_skill_permission', ['admin_user_id' => 4, 'skill_name' => 'rma', 'permission' => 'write']);
        $this->messages->expects(self::never())->method('addErrorMessage');
        $this->messages->expects(self::once())->method('addSuccessMessage');

        $this->controller('rma', [3 => '', 4 => 'write'], null, $stored)->execute();

        self::assertSame(0, $this->inspections, 'a save that gives nobody more does not need the check');
    }

    /**
     * Lowering a grant on a failing tool goes through; raising one, or adding a user, does not, and
     * the rest of the same save is still stored.
     */
    #[Test]
    public function onAFailingToolOnlyWhatGivesMoreIsHeldBack(): void
    {
        $this->checks = [ToolCheck::failure('Step "main" matches no route')];
        $this->toolRegistry->method('getToolByName')->willReturn(new FakeOptInTool('rma', ['search'], ['search']));
        $stored = (new FakePermissionChecker())
            ->withRow(3, 'rma', 'write')
            ->withRow(4, 'rma', 'read')
            ->withRow(6, 'rma', 'disabled');
        $saved = [];
        $this->connection->method('insertOnDuplicate')->willReturnCallback(
            static function (string $table, array $row) use (&$saved): int {
                $saved[$row['admin_user_id']] = $row['permission'];

                return 1;
            }
        );
        $this->messages->expects(self::once())->method('addErrorMessage')->with(self::callback(
            static fn ($phrase): bool => str_contains((string)$phrase, 'Step "main" matches no route')
                && str_contains((string)$phrase, 'Changes that take the skill away were saved')
        ));
        $this->messages->expects(self::never())->method('addSuccessMessage');

        // 3: write -> read (lower), 4: read -> write (raise), 5: nothing -> read (new), 6: disabled -> read (raise)
        $this->controller('rma', [3 => 'read', 4 => 'write', 5 => 'read', 6 => 'read'], '1', $stored)->execute();

        self::assertSame([3 => 'read'], $saved);
    }

    /**
     * The same holds for the notice: an unconfirmed first grant is held back, a Disabled row in the
     * same save is stored.
     */
    #[Test]
    public function anUnconfirmedFirstGrantDoesNotHoldBackTheRestOfTheSave(): void
    {
        $this->toolRegistry->method('getToolByName')->willReturn(new FakeOptInTool('rma', ['search'], ['search']));
        $this->connection->expects(self::once())->method('insertOnDuplicate')
            ->with('mago_skill_permission', ['admin_user_id' => 4, 'skill_name' => 'rma', 'permission' => 'disabled']);
        $this->messages->expects(self::once())->method('addErrorMessage');

        $this->controller('rma', [3 => 'write', 4 => 'disabled'])->execute();
    }

    /**
     * A row of a deactivated or deleted admin is nobody using the tool: with only such a row the
     * next grant is still the first, and the stored permission of that user is what is compared.
     */
    #[Test]
    public function raisingAReadGrantToWriteIsAGrantToo(): void
    {
        $this->checks = [ToolCheck::failure('Step "main" matches no route')];
        $this->toolRegistry->method('getToolByName')->willReturn(new FakeOptInTool('rma', ['search'], ['search']));
        $this->connection->expects(self::never())->method('insertOnDuplicate');
        $this->messages->expects(self::once())->method('addErrorMessage');

        $this->controller('rma', [3 => 'write'], '1', (new FakePermissionChecker())->withRow(3, 'rma', 'read'))
            ->execute();
    }

    /**
     * Once a user has the tool it is on: giving it to the next user is an ordinary grant.
     */
    #[Test]
    public function aToolThatIsAlreadyOnTakesAnotherUserWithoutConfirming(): void
    {
        $this->toolRegistry->method('getToolByName')->willReturn(new FakeOptInTool('rma', ['search'], ['search']));
        $this->connection->expects(self::once())->method('insertOnDuplicate');

        $this->controller('rma', [3 => 'read'], null, (new FakePermissionChecker())->withExplicitGrant('rma', 'read'))
            ->execute();
    }

    /**
     * Taking the tool away, or leaving it off, grants nothing and so asks nothing.
     */
    #[Test]
    public function disablingAToolFromAnotherModuleNeedsNoConfirmation(): void
    {
        $this->toolRegistry->method('getToolByName')->willReturn(new FakeOptInTool('rma', ['search'], ['search']));
        $this->connection->expects(self::once())->method('insertOnDuplicate')
            ->with('mago_skill_permission', ['admin_user_id' => 3, 'skill_name' => 'rma', 'permission' => 'disabled']);
        $this->connection->expects(self::once())->method('delete');
        $this->messages->expects(self::never())->method('addErrorMessage');

        $this->controller('rma', [3 => 'disabled', 4 => ''])->execute();
    }

    /**
     * A tool that fails verify is given to nobody, confirmed notice or not: the fault is the
     * module's to fix, and the admin is told which one it is.
     */
    #[Test]
    public function aToolFromAnotherModuleThatFailsVerifyIsNotSwitchedOn(): void
    {
        $this->checks = [ToolCheck::pass('named'), ToolCheck::failure('Step "main" matches no route')];
        $this->toolRegistry->method('getToolByName')->willReturn(new FakeOptInTool('rma', ['search'], ['search']));
        $this->connection->expects(self::never())->method('insertOnDuplicate');
        $this->messages->expects(self::once())->method('addErrorMessage')->with(self::callback(
            static fn ($phrase): bool => str_contains((string)$phrase, 'Step "main" matches no route')
                && str_contains((string)$phrase, 'Vendor_Returns')
                && !str_contains((string)$phrase, 'named')
        ));

        $this->controller('rma', [3 => 'write'], '1')->execute();
    }

    /**
     * Not on the first grant alone: a tool that is on and has since broken takes no new user either.
     */
    #[Test]
    public function aFailingToolTakesNoFurtherUserEither(): void
    {
        $this->checks = [ToolCheck::failure('Step "main" matches no route')];
        $this->toolRegistry->method('getToolByName')->willReturn(new FakeOptInTool('rma', ['search'], ['search']));
        $this->connection->expects(self::never())->method('insertOnDuplicate');

        $this->controller('rma', [3 => 'read'], '1', (new FakePermissionChecker())->withExplicitGrant('rma', 'read'))
            ->execute();
    }

    /**
     * A warning is the admin's to weigh, and taking a failing tool away must always work.
     */
    #[Test]
    public function aWarningDoesNotBlockAndAFailingToolCanStillBeTakenAway(): void
    {
        $this->toolRegistry->method('getToolByName')->willReturn(new FakeOptInTool('rma', ['search'], ['search']));
        $this->connection->expects(self::exactly(2))->method('insertOnDuplicate');
        $this->messages->expects(self::never())->method('addErrorMessage');

        $this->checks = [ToolCheck::warning('a public catch-all')];
        $this->controller('rma', [3 => 'read'], '1')->execute();

        $this->checks = [ToolCheck::failure('Step "main" matches no route')];
        $this->controller('rma', [3 => 'disabled'])->execute();
    }

    /**
     * Mago's own tools are not put through verify on every save.
     */
    #[Test]
    public function aToolOfMagosOwnIsNotChecked(): void
    {
        $this->checks = [ToolCheck::failure('would block')];
        $this->toolRegistry->method('getToolByName')->willReturn($this->createMock(ToolInterface::class));
        $this->connection->expects(self::once())->method('insertOnDuplicate');

        $this->controller('cms_data')->execute();

        self::assertSame(0, $this->inspections);
    }

    /**
     * @param array<int, string> $permissions
     */
    private function controller(
        string $skillName,
        array $permissions = [3 => 'read'],
        mixed $acknowledged = null,
        ?FakePermissionChecker $permissionChecker = null
    ): SavePermissions {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'skill_name' => $skillName,
                'permissions' => $permissions,
                'acknowledged' => $acknowledged,
                default => $default,
            }
        );

        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $redirectFactory = $this->createMock(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);

        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getMessageManager')->willReturn($this->messages);
        $context->method('getResultRedirectFactory')->willReturn($redirectFactory);

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return new SavePermissions(
            $context,
            $resource,
            $this->toolRegistry,
            new ErrorReporter(new ErrorLogger(new FakeLogger(), new Json()), new PiiHeuristic()),
            $permissionChecker ?? new FakePermissionChecker(),
            new SwitchOnCheck(
                $this->verifier(),
                new ErrorReporter(new ErrorLogger(new FakeLogger(), new Json()), new PiiHeuristic())
            )
        );
    }

    private function verifier(): ToolVerifier
    {
        $verifier = $this->createStub(ToolVerifier::class);
        $verifier->method('inspect')->willReturnCallback(function (): array {
            $this->inspections++;

            return $this->checks;
        });

        return $verifier;
    }
}
