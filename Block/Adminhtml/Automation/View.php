<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Block\Adminhtml\Automation;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Backend\Model\Auth\Session as AuthSession;
use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Api\Automation\AutomationStatus;
use MagoAssistant\Mago\Api\Automation\RunStatus;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Model\Automation\AutomationRepositoryInterface;
use MagoAssistant\Mago\Model\Automation\AutomationRuns;
use MagoAssistant\Mago\Service\Automation\AutomationHandlerPool;
use MagoAssistant\Mago\Service\Automation\AutomationTypes;
use MagoAssistant\Mago\Service\Time\WallClock;
use MagoAssistant\Mago\Service\Automation\Notification\AnswerHtml;
use MagoAssistant\Mago\Service\Automation\Notification\FollowUp;
use MagoAssistant\Mago\Service\Automation\Notification\RecipientResolver;

/**
 * The page of one automation: what it does, when, who hears about it, and what its runs found
 */
class View extends Template
{
    private const ACL_ASSISTANT = 'MagoAssistant_Mago::assistant_read';

    private ?Automation $automation = null;

    public function __construct(
        Context $context,
        private readonly AutomationRepositoryInterface $automations,
        private readonly AutomationRuns $runs,
        private readonly AutomationHandlerPool $handlerPool,
        private readonly AutomationTypes $types,
        private readonly WallClock $clock,
        private readonly AnswerHtml $answerHtml,
        private readonly AuthSession $authSession,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getAutomation(): ?Automation
    {
        return $this->automation ??= $this->automations->getById((int)$this->getRequest()->getParam('id'));
    }

    public function getDescription(): string
    {
        $automation = $this->getAutomation();
        $handler = $automation === null ? null : $this->handlerPool->get($automation->type);

        return $automation === null || $handler === null ? '' : $handler->describe($automation->definition);
    }

    public function getTypeLabel(): string
    {
        return $this->types->label((string)$this->getAutomation()?->type);
    }

    public function getChangeExample(): string
    {
        return $this->types->changeExample((string)$this->getAutomation()?->type);
    }

    public function isActive(): bool
    {
        return $this->getAutomation()?->status === AutomationStatus::Active;
    }

    /**
     * @return array{owner: string, next_run_at: ?string, created_at: ?string}
     */
    public function getDetails(): array
    {
        return $this->runs->details((int)$this->getAutomation()?->id);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRuns(): array
    {
        return $this->runs->forAutomation((int)$this->getAutomation()?->id);
    }

    public function getRunStatusLabel(string $status): string
    {
        return RunStatus::tryFrom($status)?->label() ?? $status;
    }

    public function getRunTone(string $status): string
    {
        return match (RunStatus::tryFrom($status)) {
            RunStatus::Succeeded, RunStatus::NothingToDo => 'completed',
            RunStatus::NeedsAttention, RunStatus::StillFailing => 'paused',
            RunStatus::WaitingForApproval => 'waiting_for_approval',
            RunStatus::Failed => 'failed',
            default => 'running',
        };
    }

    public function formatMoment(?string $utc): string
    {
        return $utc === null || $utc === '' ? '' : (string)$this->formatDate($utc, \IntlDateFormatter::MEDIUM, true);
    }

    public const REFRESH_SECONDS = 10;

    /** A due run that has not started after this long points at cron not running */
    private const LATE_SECONDS = 300;

    /**
     * Whether a run is due (asked for with Run Now, or scheduled) and waits for cron to start it
     */
    public function isWaitingToRun(): bool
    {
        $nextRun = $this->getDetails()['next_run_at'];

        return $this->isActive() && $nextRun !== null && strtotime($nextRun . ' UTC') <= $this->clock->now()->getTimestamp();
    }

    public function isLate(): bool
    {
        $nextRun = (string)$this->getDetails()['next_run_at'];

        return $this->isWaitingToRun() && $this->clock->now()->getTimestamp() - (int)strtotime($nextRun . ' UTC') > self::LATE_SECONDS;
    }

    /**
     * Who heard about a run, in words: what went out for that run, or "—" when nobody did
     *
     * @param array<string, mixed> $run
     */
    public function getNotifiedLabel(array $run): string
    {
        $notifiedTo = trim((string)($run['notified_to'] ?? ''));
        if ($notifiedTo !== '') {
            return $notifiedTo;
        }

        $count = (int)($run['notified_count'] ?? 0);

        return match ($count) {
            0 => '—',
            1 => (string)__('1 notification'),
            default => (string)__('%1 notifications', $count),
        };
    }

    /**
     * Whether "Ask Mago about this" shows: the run's conversation is the owner's, and the chat
     * opens only your own
     */
    public function canAskAboutAnswers(): bool
    {
        $automation = $this->getAutomation();

        return $automation !== null
            && $this->_authorization->isAllowed(self::ACL_ASSISTANT)
            && FollowUp::canAsk($automation, (int)$this->authSession->getUser()?->getId());
    }

    /**
     * The conversation to open in the chat on arrival, from the email's link; 0 for none
     */
    public function getConversationToOpen(): int
    {
        return $this->canAskAboutAnswers() ? max(0, (int)$this->getRequest()->getParam(FollowUp::PARAM)) : 0;
    }

    /**
     * The answer of a run, as the email showed it: customer data only for an admin who may see
     * customers. The developer's conversation page is no place for a merchant to read it.
     */
    public function getAnswerHtml(int $conversationId): ?string
    {
        return $this->answerHtml->ofConversation(
            $conversationId,
            $this->_authorization->isAllowed(RecipientResolver::CUSTOMER_DATA_RESOURCE)
        );
    }

    /**
     * What became of the job a run started, when that differs from what the run said at the time:
     * "Job #13 was cancelled; nothing was changed."
     *
     * @param array<string, mixed> $run
     */
    public function getJobOutcome(array $run): string
    {
        $jobId = (int)($run['job_id'] ?? 0);
        $applied = (int)($run['job_applied'] ?? 0);

        return match (JobStatus::tryFrom((string)($run['job_status'] ?? ''))) {
            JobStatus::Cancelled => $applied === 0
                ? (string)__('Job #%1 was cancelled; nothing was changed.', $jobId)
                : (string)__('Job #%1 was cancelled after %2 changes were saved.', $jobId, $applied),
            JobStatus::Completed => (string)__('Job #%1 is done: %2 changes saved.', $jobId, $applied),
            JobStatus::Failed => (string)__('Job #%1 failed.', $jobId),
            default => '',
        };
    }

    public function getJobUrl(int $jobId): string
    {
        return $this->getUrl('mago/jobs/view', ['id' => $jobId]);
    }
}
