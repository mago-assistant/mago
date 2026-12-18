<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Automation;

use MagoAssistant\Mago\Test\Unit\Fakes\FakeConversationRepository;
use MagoAssistant\Mago\Service\Automation\Notification\AnswerHtml;
use Magento\Framework\Escaper;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\Automation\AutomationStatus;
use MagoAssistant\Mago\Api\Automation\NewAutomation;
use MagoAssistant\Mago\Api\Automation\Recipients;
use MagoAssistant\Mago\Api\Automation\RunStatus;
use MagoAssistant\Mago\Api\Automation\Schedule;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Model\Config\AutomationsConfig;
use MagoAssistant\Mago\Service\Acl\AdminAccess;
use MagoAssistant\Mago\Service\Acl\ActingAdmin;
use MagoAssistant\Mago\Service\Automation\AutomationHandlerPool;
use MagoAssistant\Mago\Service\Automation\AutomationRunner;
use MagoAssistant\Mago\Service\Automation\Notification\AutomationNotifier;
use MagoAssistant\Mago\Service\Automation\Notification\MarkdownEmail;
use MagoAssistant\Mago\Service\Automation\Notification\Recipient;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Privacy\ConversationVault;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAdminsAuthorizationFactory;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAutomationHandler;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAutomationRepository;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeBackendUrl;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeChannel;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeClock;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLogger;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeMonotonicClock;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeRecipientResolver;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeScopeConfig;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeStoreTimezone;
use MagoAssistant\Mago\Test\Unit\Service\Docs\FakeLockManager;
use MagoAssistant\Mago\Test\Unit\Fakes\FakePermissionCache;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeEventManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AutomationRunnerTest extends TestCase
{
    private const ADMIN_USER_ID = 7;
    private const TYPE = 'fake_check';

    private FakeAutomationRepository $automations;
    private FakeAdminsAuthorizationFactory $authorizations;
    private FakeClock $clock;
    private FakeChannel $channel;
    private ActingAdmin $actingAdmin;
    private FakeAutomationHandler $handler;
    private FakeEventManager $events;

    protected function setUp(): void
    {
        $this->automations = new FakeAutomationRepository();
        $this->authorizations = new FakeAdminsAuthorizationFactory([self::ADMIN_USER_ID => ['Magento_Catalog::products']]);
        $this->clock = new FakeClock('2026-12-15 06:00:00');
        $this->channel = new FakeChannel();
        $this->actingAdmin = new ActingAdmin();
        $this->handler = new FakeAutomationHandler($this->actingAdmin);
        $this->events = new FakeEventManager();
    }

    #[Test]
    public function itRunsADueAutomationAsItsOwnerAndSetsTheNextRun(): void
    {
        $id = $this->givenAutomation('2026-12-15 05:59:00');

        $this->runner()->run();

        self::assertSame([self::ADMIN_USER_ID], $this->handler->actingAdmins());
        self::assertNull($this->actingAdmin->adminUserId());
        self::assertSame('2026-12-15 07:00', $this->automations->nextRunAt($id)?->format('Y-m-d H:i'));
        self::assertSame(RunStatus::Succeeded, $this->automations->runs()[0]['result']?->status);
    }

    #[Test]
    public function itLeavesAnAutomationThatIsNotDueYet(): void
    {
        $this->givenAutomation('2026-12-15 06:01:00');

        $this->runner()->run();

        self::assertSame([], $this->handler->actingAdmins());
        self::assertSame([], $this->automations->runs());
    }

    #[Test]
    public function itEmailsAReportAndKeepsTheInboxForProblems(): void
    {
        $this->givenAutomation('2026-12-15 05:59:00');

        $this->runner()->run();

        self::assertSame(['owner@example.com'], array_column($this->channel->emails(), 'to'));
        self::assertSame([], $this->channel->notices());
        self::assertSame(1, $this->automations->runs()[0]['notified']);
        self::assertSame('Email to Owner', $this->automations->runs()[0]['notified_to'] ?? '');
    }

    #[Test]
    public function itPausesAndTellsTheRecipientsWhenTheOwnerLostAPermission(): void
    {
        $id = $this->givenAutomation('2026-12-15 05:59:00');
        $this->authorizations->givenAdminHolds(self::ADMIN_USER_ID, []);

        $this->runner()->run();

        $automation = $this->automations->getById($id);
        self::assertSame([], $this->handler->actingAdmins());
        self::assertSame(AutomationStatus::Paused, $automation?->status);
        self::assertStringContainsString('Magento_Catalog::products', $automation->statusMessage);
        self::assertSame('Weekly check is paused', $this->channel->emails()[0]['subject']);
        self::assertTrue($this->channel->notices()[0]['isProblem'] ?? false);
    }

    #[Test]
    public function itRecordsAFailedRunAndKeepsTheSchedule(): void
    {
        $id = $this->givenAutomation('2026-12-15 05:59:00');
        $this->handler->givenRunThrows(new \RuntimeException('SQLSTATE[HY000] gone away'));

        $this->runner()->run();

        $run = $this->automations->runs()[0]['result'];
        self::assertSame(RunStatus::Failed, $run?->status);
        self::assertStringNotContainsString('SQLSTATE', (string)$run->message);
        self::assertSame(AutomationStatus::Active, $this->automations->getById($id)?->status);
        self::assertSame('2026-12-15 07:00', $this->automations->nextRunAt($id)?->format('Y-m-d H:i'));
    }

    #[Test]
    public function itSkipsAnAutomationThatWasPausedAfterTheBatchWasFetched(): void
    {
        $this->givenAutomation('2026-12-15 05:58:00');
        $second = $this->givenAutomation('2026-12-15 05:59:00');
        $this->handler->whileRunning(fn () => $this->automations->changeStatus($second, AutomationStatus::Paused, 'Paused by michiel.'));

        $this->runner()->run();

        self::assertSame([self::ADMIN_USER_ID], $this->handler->actingAdmins());
        self::assertCount(1, $this->automations->runs());
        self::assertSame(1, $this->automations->runs()[0]['automation']);
    }

    #[Test]
    public function itTellsOtherModulesAboutEveryRunIncludingOnesThatPause(): void
    {
        $this->givenAutomation('2026-12-15 05:58:00');
        $paused = $this->givenAutomation('2026-12-15 05:59:00');
        $this->authorizations->givenAdminHolds(self::ADMIN_USER_ID, ['Magento_Catalog::products']);
        $this->handler->whileRunning(fn () => $this->authorizations->givenAdminHolds(self::ADMIN_USER_ID, []));

        $this->runner()->run();

        $runs = $this->events->dataOf(AutomationRunner::EVENT_RUN_FINISHED);
        self::assertSame([RunStatus::Succeeded, RunStatus::NeedsAttention], array_map(static fn (array $data): RunStatus => $data['result']->status, $runs));
        self::assertSame($paused, $runs[1]['automation']->id);
    }

    #[Test]
    public function itRunsNothingWhenAutomationsAreSwitchedOff(): void
    {
        $this->givenAutomation('2026-12-15 05:59:00');

        $this->runner(isEnabled: false)->run();

        self::assertSame([], $this->handler->actingAdmins());
    }

    private function givenAutomation(string $nextRunUtc): int
    {
        return $this->automations->create(
            new NewAutomation(
                self::ADMIN_USER_ID,
                'Weekly check',
                self::TYPE,
                [],
                Schedule::fromArray(['frequency' => Schedule::DAILY, 'time' => '08:00']),
                Recipients::fromArray([])
            ),
            new \DateTimeImmutable($nextRunUtc, new \DateTimeZone('UTC'))
        );
    }

    private function runner(bool $isEnabled = true): AutomationRunner
    {
        $vault = new ConversationVault();
        $errorReporter = new ErrorReporter(new ErrorLogger(new FakeLogger(), new Json()), new PiiHeuristic());

        return new AutomationRunner(
            new AutomationsConfig(new FakeScopeConfig([
                'mago/general/enabled' => '1',
                AutomationsConfig::XML_PATH_ENABLED => $isEnabled ? '1' : '0',
            ])),
            new FakeLockManager(),
            $this->automations,
            new AutomationHandlerPool([self::TYPE => $this->handler]),
            new AdminAccess($this->authorizations),
            $this->actingAdmin,
            new AutomationNotifier(
                new FakeRecipientResolver([new Recipient('owner@example.com', 'Owner', true)]),
                $this->channel,
                new AnswerHtml(
                    new MarkdownEmail(new Escaper(), new Json()),
                    new PrivacyService(new PrivacyFilter($vault, new PiiHeuristic()), $vault, new PiiHeuristic()),
                    new Escaper(),
                    new FakeConversationRepository()
                ),
                new PrivacyService(new PrivacyFilter($vault, new PiiHeuristic()), $vault, new PiiHeuristic()),
                new FakeBackendUrl(),
                $errorReporter
            ),
            $errorReporter,
            $this->clock,
            new FakeMonotonicClock(),
            new FakeStoreTimezone(),
            new FakePermissionCache(),
            $this->events
        );
    }
}
