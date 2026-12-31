<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Handler;

use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Api\Automation\AutomationException;
use MagoAssistant\Mago\Api\Automation\AutomationHandlerInterface;
use MagoAssistant\Mago\Api\Automation\RunResult;
use MagoAssistant\Mago\Api\Automation\RunStatus;
use MagoAssistant\Mago\Api\Automation\Schedule;
use MagoAssistant\Mago\Api\ChatServiceInterface;
use MagoAssistant\Mago\Api\ConversationRepositoryInterface;
use MagoAssistant\Mago\Service\Automation\ScheduledRunContext;
use MagoAssistant\Mago\Service\Conversation\ToolHistoryWriter;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;
use MagoAssistant\Mago\Service\Time\StoreTimezoneInterface;
use Psr\Clock\ClockInterface;

/**
 * A question Mago answers on a schedule, such as a daily sales briefing. Each run starts a new
 * conversation for the owner, so the answer is kept like any other and the owner can ask follow-up
 * questions there. A scheduled run never changes anything: a change the model proposes is dropped
 * and the answer says so.
 */
class ScheduledPromptHandler implements AutomationHandlerInterface
{
    /**
     * Every run asks the AI and sends its answer: more often than hourly is paid spam. Wanting to know
     * quickly when something happens is what health checks and product watches are for, without AI.
     */
    public const TOO_OFTEN = 'A scheduled question runs at most once an hour, because every run asks the AI and sends the answer. '
        . 'To be told quickly when something happens, set up a health check or a product watch instead.';

    public const TYPE = 'scheduled_prompt';
    public const ACL_ASSISTANT = 'MagoAssistant_Mago::assistant_read';

    private const MAX_PROMPT_LENGTH = 4000;
    private const TITLE_DATE_FORMAT = 'j M';

    public function __construct(
        private readonly ChatServiceInterface $chatService,
        private readonly ConversationRepositoryInterface $conversations,
        private readonly PrivacyService $privacyService,
        private readonly ScheduledRunContext $runContext,
        private readonly StoreTimezoneInterface $storeTimezone,
        private readonly ClockInterface $clock,
        private readonly ToolHistoryWriter $toolHistoryWriter
    ) {
    }

    public function normalise(array $definition): array
    {
        $prompt = trim((string)($definition['prompt'] ?? ''));
        if ($prompt === '') {
            throw AutomationException::because('A scheduled question needs the question to ask.');
        }
        if (mb_strlen($prompt) > self::MAX_PROMPT_LENGTH) {
            throw AutomationException::because(sprintf('The question takes at most %d characters.', self::MAX_PROMPT_LENGTH));
        }
        if (is_array($definition['schedule'] ?? null) && Schedule::fromArray($definition['schedule'])->isMoreOftenThanHourly()) {
            throw AutomationException::because(self::TOO_OFTEN);
        }

        return ['prompt' => $prompt];
    }

    public function describe(array $definition): string
    {
        return sprintf('Asks Mago: "%s"', mb_strimwidth((string)($definition['prompt'] ?? ''), 0, 200, '…'));
    }

    public function getRequiredAclResources(array $definition): array
    {
        return [self::ACL_ASSISTANT];
    }

    public function run(Automation $automation): RunResult
    {
        $title = sprintf('%s · %s', $automation->name, $this->clock->now()->setTimezone($this->storeTimezone->timezone())->format(self::TITLE_DATE_FORMAT));
        $conversationId = $this->conversations->create($automation->adminUserId);
        $this->privacyService->beginConversation($conversationId);
        $this->conversations->updateTitle($conversationId, $this->privacyService->safeTitle($this->privacyService->scrubText($title)));

        $question = $this->privacyService->scrubText((string)($automation->definition['prompt'] ?? ''));
        $this->conversations->addMessage($conversationId, 'user', $question);

        $response = $this->runContext->during(fn (): array => $this->chatService->processMessage(
            [['role' => 'user', 'content' => $question]],
            $conversationId,
            $automation->adminUserId
        ));
        $answer = $this->answer($response);
        $this->toolHistoryWriter->storeReads($conversationId, $response);
        $this->conversations->addMessage($conversationId, 'assistant', $answer);

        return new RunResult(
            RunStatus::Succeeded,
            (string)__('Answered. The answer is under "Read the answer" on the automation page.'),
            $title,
            $answer,
            $conversationId
        );
    }

    /**
     * @param array<string, mixed> $response
     */
    private function answer(array $response): string
    {
        $content = trim((string)($response['content'] ?? ''));
        if (($response['pending_confirmation'] ?? false) === true) {
            $content .= "\n\n" . (string)__('Mago wanted to change something, but a scheduled question never changes anything. Ask in the chat if you want that change.');
        }

        return $content === '' ? (string)__('Mago gave no answer this time.') : trim($content);
    }
}
