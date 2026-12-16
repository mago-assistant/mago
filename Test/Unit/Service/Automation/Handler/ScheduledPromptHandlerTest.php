<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Automation\Handler;

use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Api\Automation\AutomationStatus;
use MagoAssistant\Mago\Api\Automation\Recipients;
use MagoAssistant\Mago\Api\Automation\RunStatus;
use MagoAssistant\Mago\Api\Automation\Schedule;
use MagoAssistant\Mago\Service\Automation\Handler\ScheduledPromptHandler;
use MagoAssistant\Mago\Service\Automation\ScheduledRunContext;
use MagoAssistant\Mago\Service\Automation\ScheduledRunPromptContributor;
use MagoAssistant\Mago\Service\Privacy\ConversationVault;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeChatService;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeClock;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConversationRepository;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeStoreTimezone;
use MagoAssistant\Mago\Service\Conversation\ToolHistoryWriter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A question Mago answers on a schedule: in a conversation of its own, read-only, as its owner
 */
final class ScheduledPromptHandlerTest extends TestCase
{
    private const OWNER = 7;

    private FakeChatService $chat;
    private FakeConversationRepository $conversations;
    private ScheduledRunContext $runContext;

    protected function setUp(): void
    {
        $this->chat = new FakeChatService(static fn (array $toolCall): array => []);
        $this->chat->response = ['content' => 'Revenue last week: €1,572.'];
        $this->conversations = new FakeConversationRepository();
        $this->runContext = new ScheduledRunContext();
    }

    #[Test]
    public function itAnswersInANewConversationOfTheOwnerAndSendsTheAnswer(): void
    {
        $result = $this->handler()->run($this->automation());

        self::assertSame(RunStatus::Succeeded, $result->status);
        self::assertSame('Monday overview · 15 Dec', $result->subject);
        self::assertSame('Revenue last week: €1,572.', $result->message);
        self::assertSame(self::OWNER, (int)$this->conversations->getById((int)$result->conversationId)['admin_user_id']);
        self::assertSame([['role' => 'user', 'content' => 'How did revenue do last week?']], $this->chat->receivedMessages[0]);
    }

    #[Test]
    public function itKeepsTheLookupsWithTheirResultsSoAFollowUpKnowsWhereTheAnswerCameFrom(): void
    {
        $this->chat->response = [
            'content' => 'Revenue last week: €1,572.',
            'stored_reads' => [
                'tool_calls' => [['id' => 'call_1', 'name' => 'sales_report', 'input' => ['period' => 'last_week']]],
                'results' => ['call_1' => '{"revenue":1572}'],
            ],
        ];

        $conversationId = (int)$this->handler()->run($this->automation())->conversationId;

        self::assertSame(
            ['user', 'assistant', 'tool', 'assistant'],
            array_column($this->conversations->getMessages($conversationId), 'role')
        );
        self::assertSame('{"revenue":1572}', $this->conversations->messagesWithRole($conversationId, 'tool')[0]['content'] ?? null);
    }

    #[Test]
    public function itTellsTheAiThatNobodyIsReadingAlongWhileItAnswers(): void
    {
        $contributor = new ScheduledRunPromptContributor($this->runContext);
        $promptDuringRun = '';
        $this->chat->whileProcessing = function () use ($contributor, &$promptDuringRun): void {
            $promptDuringRun = $contributor->contribute(null, self::OWNER);
        };

        $this->handler()->run($this->automation());

        self::assertStringContainsString('Never propose a change', $promptDuringRun);
        self::assertSame('', $contributor->contribute(null, self::OWNER));
    }

    #[Test]
    public function itSaysAChangeTheAiWantedWasNotMade(): void
    {
        $this->chat->response = ['content' => 'I can lower the price.', 'pending_confirmation' => true];

        $result = $this->handler()->run($this->automation());

        self::assertStringContainsString('a scheduled question never changes anything', (string)$result->message);
    }

    #[Test]
    public function aScheduledQuestionRunsAtMostOnceAnHour(): void
    {
        $question = ['prompt' => 'How are sales going?'];

        $hourly = $this->handler()->normalise($question + ['schedule' => ['frequency' => 'hourly']]);
        $everyThreeHours = $this->handler()->normalise($question + ['schedule' => ['frequency' => 'every_minutes', 'interval_minutes' => 180]]);

        self::assertSame($question, $hourly);
        self::assertSame($question, $everyThreeHours);
        $this->expectExceptionMessage('runs at most once an hour');
        $this->handler()->normalise($question + ['schedule' => ['frequency' => 'every_minutes', 'interval_minutes' => 30]]);
    }

    private function handler(): ScheduledPromptHandler
    {
        $vault = new ConversationVault();

        return new ScheduledPromptHandler(
            $this->chat,
            $this->conversations,
            new PrivacyService(new PrivacyFilter($vault, new PiiHeuristic()), $vault, new PiiHeuristic()),
            $this->runContext,
            new FakeStoreTimezone(),
            new FakeClock('2026-12-15 12:00:00'),
            new ToolHistoryWriter($this->conversations)
        );
    }

    private function automation(): Automation
    {
        return new Automation(
            1,
            self::OWNER,
            'Monday overview',
            ScheduledPromptHandler::TYPE,
            ['prompt' => 'How did revenue do last week?'],
            Schedule::fromArray(['frequency' => Schedule::WEEKLY, 'weekday' => 1, 'time' => '09:00']),
            Recipients::fromArray([]),
            [],
            AutomationStatus::Active,
            ''
        );
    }
}
