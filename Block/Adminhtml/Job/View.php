<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Block\Adminhtml\Job;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Controller\Adminhtml\Jobs\Control;
use MagoAssistant\Mago\Model\Job\JobDetails;
use MagoAssistant\Mago\Model\Job\JobItemList;
use MagoAssistant\Mago\Model\Job\JobItemRepositoryInterface;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;
use MagoAssistant\Mago\Service\Job\JobHandlerPool;
use MagoAssistant\Mago\Service\Job\JobPermission;
use MagoAssistant\Mago\Service\Automation\Handler\UnattendedChanges;
use MagoAssistant\Mago\Service\Job\ChangeSummary;
use MagoAssistant\Mago\Service\Job\JobControl;
use MagoAssistant\Mago\Service\Job\JobDisplayStatus;
use MagoAssistant\Mago\Service\Job\JobProgress;
use MagoAssistant\Mago\Service\Job\JobSummary;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\EditableText;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProposalEditor;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\TextJobPlan;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductHtml;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductUpdateJobHandler;


/**
 * The page of one background job: what it does, how far it got, what needs the admin, and the
 * outcome per item with the values before and after.
 */
class View extends Template
{
    public const ITEM_STATUS_PARAM = 'item_status';

    /** Counts and filters list what needs the admin first */
    private const COUNT_ORDER = [
        ItemStatus::Proposed, ItemStatus::Failed, ItemStatus::Unverified, ItemStatus::Applied, ItemStatus::Checked,
        ItemStatus::Rejected, ItemStatus::Expired, ItemStatus::Skipped, ItemStatus::NotStarted, ItemStatus::Approved, ItemStatus::Pending, ItemStatus::Running,
    ];

    public const REFRESH_SECONDS = 10;

    /** Lengths search engines show, to count a written meta text against */
    private const COUNTED_FIELDS = ['meta_title' => 70, 'meta_description' => 160];
    private const PRODUCT_ENTITY = 'product';

    private ?Job $job = null;

    private ?bool $mayApprove = null;

    /** @var array{0: ?EditableText}|null */
    private ?array $editableText = null;

    /** @var array<string, int>|null */
    private ?array $counts = null;

    public function __construct(
        Context $context,
        private readonly JobRepositoryInterface $jobs,
        private readonly JobItemRepositoryInterface $items,
        private readonly JobItemList $itemList,
        private readonly ChangeSummary $changeSummary,
        private readonly JobSummary $jobSummary,
        private readonly JobDetails $jobDetails,
        private readonly JobHandlerPool $handlerPool,
        private readonly JobPermission $jobPermission,
        private readonly ProposalEditor $proposalEditor,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getJob(): ?Job
    {
        return $this->job ??= $this->jobs->getById((int)$this->getRequest()->getParam('id'));
    }

    /**
     * @return array<string, int> item status => number of items
     */
    public function getCounts(): array
    {
        $job = $this->getJob();

        return $this->counts ??= $job === null ? [] : $this->items->countByStatus($job->id);
    }

    public function getProgress(): JobProgress
    {
        return JobProgress::of($this->getJob()->status ?? JobStatus::Queued, $this->getCounts());
    }

    public function getDisplayStatus(): JobDisplayStatus
    {
        return $this->getProgress()->displayStatus;
    }

    /**
     * @return list<string>
     */
    public function getSummaryLines(): array
    {
        $job = $this->getJob();

        return $job === null ? [] : $this->jobSummary->lines($job);
    }

    public function isWaitingForApproval(): bool
    {
        return $this->getProgress()->isWaitingForApproval();
    }

    public function getProgressPercentage(): int
    {
        return $this->getProgress()->percentage();
    }

    public function getProgressText(): string
    {
        return $this->getProgress()->text();
    }

    /**
     * Counts in the order an admin reads them, problems first, without the ones that are zero
     *
     * @return array<string, int> label => count
     */
    public function getCountLines(): array
    {
        $lines = [];
        foreach (self::COUNT_ORDER as $status) {
            $count = $this->getCounts()[$status->value] ?? 0;
            if ($count > 0) {
                $lines[$status->label()] = $count;
            }
        }

        return $lines;
    }

    public function getSkuFallback(array $item): string
    {
        return (string)(($item['label'] ?? '') ?: ($item['sku'] ?? '') ?: $item['entity_ref']);
    }

    public function isRefreshing(): bool
    {
        return in_array($this->getJob()?->status, [JobStatus::Queued, JobStatus::Running], true);
    }

    /**
     * @return array{approved_by: string, created_at: ?string, started_at: ?string, finished_at: ?string}
     */
    public function getDetails(): array
    {
        $job = $this->getJob();

        return $job === null
            ? ['approved_by' => '', 'created_at' => null, 'started_at' => null, 'finished_at' => null]
            : $this->jobDetails->forJob($job->id);
    }

    public function formatMoment(?string $utc): string
    {
        return $utc === null || $utc === '' ? '' : (string)$this->formatDate($utc, \IntlDateFormatter::MEDIUM, true);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getItems(): array
    {
        $job = $this->getJob();

        if ($job === null) {
            return [];
        }

        $status = $this->getItemStatusFilter();
        if ($status !== null) {
            return $this->itemList->withStatus($job->id, $status);
        }

        return $this->isWaitingForApproval() ? $this->itemList->forReview($job->id) : $this->itemList->forJob($job->id);
    }

    /**
     * The job's status line. A pause that landed while the last product was written leaves nothing
     * for Resume: then it says what is left to do instead.
     */
    public function getStatusMessage(): string
    {
        $job = $this->getJob();
        if ($job === null) {
            return '';
        }
        $isNothingLeft = ($this->getCounts()[ItemStatus::Pending->value] ?? 0) === 0;
        if ($job->status === JobStatus::Paused && $isNothingLeft && $job->statusMessage === (string)__(JobControl::PAUSED_BY_ADMIN)) {
            return ($this->getCounts()[ItemStatus::Proposed->value] ?? 0) > 0
                ? (string)__('Paused by an admin. Everything is done; approve or reject the changes below.')
                : (string)__('Paused by an admin. Everything is done.');
        }

        return $job->statusMessage;
    }

    /**
     * The status the product list is filtered on, from the page's address so a refresh keeps it
     */
    public function getItemStatusFilter(): ?ItemStatus
    {
        return ItemStatus::tryFrom((string)$this->getRequest()->getParam(self::ITEM_STATUS_PARAM));
    }

    /**
     * "All" and every status the job's products have, with their counts, in the order of the counts
     * table: what needs the admin first
     *
     * @return list<array{label: string, count: int, url: string, isOn: bool}>
     */
    public function getItemFilters(): array
    {
        $job = $this->getJob();
        if ($job === null) {
            return [];
        }
        $current = $this->getItemStatusFilter();
        $statuses = array_values(array_filter(
            self::COUNT_ORDER,
            fn (ItemStatus $status): bool => ($this->getCounts()[$status->value] ?? 0) > 0 || $status === $current
        ));

        return array_merge(
            [[
                'label' => (string)__('All'),
                'count' => array_sum($this->getCounts()),
                'url' => $this->getUrl('mago/jobs/view', ['id' => $job->id]),
                'isOn' => $current === null,
            ]],
            array_map(
                fn (ItemStatus $status): array => [
                    'label' => $status->label(),
                    'count' => $this->getCounts()[$status->value] ?? 0,
                    'url' => $this->getUrl('mago/jobs/view', ['id' => $job->id, self::ITEM_STATUS_PARAM => $status->value]),
                    'isOn' => $current === $status,
                ],
                $statuses
            )
        );
    }

    /**
     * Failed products the admin could retry, if the job had not used up its AI budget: the page says
     * why there is no Retry and what to do instead
     */
    public function isRetryBlockedByBudget(): bool
    {
        $job = $this->getJob();

        return $job?->status === JobStatus::Completed
            && $job->isAiBudgetSpent()
            && ($this->getCounts()[ItemStatus::Failed->value] ?? 0) > 0
            && $this->canApprove();
    }

    /**
     * Retrying one failed product needs the same permission as approving, like retrying all of them
     */
    public function canRetryItems(): bool
    {
        $job = $this->getJob();

        return $job?->status === JobStatus::Completed && !$job->isAiBudgetSpent() && $this->canApprove();
    }

    public function getPageSize(): int
    {
        return JobItemList::PAGE_SIZE;
    }

    /**
     * What the item changed, or for a proposal that was never written, what it would have changed
     *
     * @param array<string, mixed> $item
     * @return list<array{field: string, label: string, old: ?string, new: ?string, difference: string}>
     */
    public function getChanges(array $item): array
    {
        return $this->changeSummary->ofItem($item);
    }

    /**
     * "142 / 160 characters" for fields search engines cut off, with whether it is too long. For the
     * field the AI writes, the job's own limit counts when the admin set a shorter one, so the
     * counter and the rule that failed a text say the same number.
     *
     * @return array{text: string, isTooLong: bool}|null
     */
    public function getLengthNote(string $field, ?string $value): ?array
    {
        $limit = self::COUNTED_FIELDS[$field] ?? null;
        $jobLimit = $this->getJobTextLimit($field);
        if ($limit !== null && $jobLimit !== null) {
            $limit = min($limit, $jobLimit);
        }
        if ($limit === null || $value === null) {
            return null;
        }

        $length = mb_strlen($value);

        return $length > $limit
            ? ['text' => (string)__('%1 / %2 characters, too long', $length, $limit), 'isTooLong' => true]
            : ['text' => (string)__('%1 / %2 characters', $length, $limit), 'isTooLong' => false];
    }

    /**
     * The max_length the admin gave the AI for this field, when the job writes it
     */
    private function getJobTextLimit(string $field): ?int
    {
        $generation = $this->getJob()?->definition['change']['generate_text'] ?? null;
        if (!is_array($generation) || ($generation['attribute'] ?? null) !== $field || !is_numeric($generation['max_length'] ?? null)) {
            return null;
        }

        return (int)$generation['max_length'];
    }

    /**
     * A written value as the storefront shows it: the simple formatting it may have is kept, anything
     * else is escaped
     */
    public function renderValue(string $value): string
    {
        if (preg_match('/<[a-z!\/]/i', $value) !== 1) {
            return $this->escapeHtml($value);
        }

        $allowed = '<' . implode('><', ProductHtml::ALLOWED_TAGS) . '>';
        $html = (string)preg_replace('/<([a-z0-9]+)\s[^>]*>/i', '<$1>', strip_tags($value, $allowed));

        return '<div class="mago-job-change-html">' . $html . '</div>';
    }

    /**
     * What to call the new value of an item: only an applied item has it on the product
     */
    /**
     * In an undo job the old value is what the product holds now, and the new one what goes back
     */
    public function getOldValueLabel(string $status): string
    {
        return $this->getUndoneJob() !== null && !$this->isWrittenStatus($status) ? (string)__('Now:') : (string)__('Before:');
    }

    public function getNewValueLabel(string $status): string
    {
        if ($this->getUndoneJob() !== null && $this->isWaitingStatus($status)) {
            return (string)__('Goes back to:');
        }
        if ($this->getUndoneJob() !== null && !$this->isWrittenStatus($status)) {
            return (string)__('Not put back:');
        }

        return match (ItemStatus::tryFrom($status)) {
            ItemStatus::Applied, ItemStatus::Checked, ItemStatus::Unverified => (string)__('After:'),
            ItemStatus::Proposed => (string)__('Proposed:'),
            ItemStatus::Approved => (string)__('To be saved:'),
            default => (string)__('Not saved:'),
        };
    }

    public function getStatusLabel(string $status): string
    {
        return ItemStatus::tryFrom($status)?->label() ?? $status;
    }

    public function getItemUrl(array $item): ?string
    {
        return ($item['entity_type'] ?? '') === self::PRODUCT_ENTITY
            ? $this->getUrl('catalog/product/edit', ['id' => (int)$item['entity_ref']])
            : null;
    }

    public function canManage(): bool
    {
        return $this->_authorization->isAllowed(Control::ADMIN_RESOURCE);
    }

    /**
     * Approving saves the changes, so it needs the same permissions as the change itself
     */
    public function canApprove(): bool
    {
        if ($this->mayApprove !== null) {
            return $this->mayApprove;
        }
        $job = $this->getJob();
        $handler = $job === null ? null : $this->handlerPool->get($job->type);

        return $this->mayApprove = $this->canManage() && $job !== null && $handler !== null
            && $this->jobPermission->mayApprove($job, $handler, $this->_authorization);
    }

    /**
     * The job-action.js options of an action on one item, with its confirmation
     */
    public function getItemAction(int $itemId, string $operation, string $title, string $message, string $ok, string $cancel): string
    {
        return JobActionButton::json(JobActionButton::inBackground(JobActionButton::options(
            $this->getUrl('mago/jobs/control'),
            ['id' => $this->getJob()?->id, 'item_id' => $itemId, 'operation' => $operation],
            $title,
            $message,
            $ok,
            $cancel
        )));
    }

    /**
     * The job-action.js options of an action on one item that needs no confirmation
     */
    /**
     * What the Edit button of a proposed text needs, or null when this change cannot be edited here
     *
     * @param array{field: string, new: ?string} $change
     */
    public function getEditOptions(int $itemId, array $change): ?string
    {
        $editable = $this->editableText();
        if ($editable === null || $editable->field !== $change['field'] || !$this->canApprove()) {
            return null;
        }

        return JobActionButton::json([
            'action' => $this->getUrl('mago/jobs/control'),
            'data' => ['id' => $this->getJob()?->id, 'item_id' => $itemId, 'operation' => Control::OPERATION_EDIT_ITEM],
            'text' => (string)$change['new'],
            'maxLength' => $editable->rules->maxLength,
            'allowsHtml' => $editable->rules->allowsHtml,
            'labels' => [
                'saveAndApprove' => (string)__('Save and approve'),
                'save' => (string)__('Only save my text'),
                'cancel' => (string)__('Cancel'),
                'count' => (string)__('%1 / %2 characters'),
                'field' => (string)__('Your text'),
                'offline' => (string)__('Your text could not be sent. Check your connection and try again.'),
            ],
        ]);
    }

    /**
     * The tokens the provider reported, which are exact, and what they come to at the one price the
     * module knows (Claude Sonnet's, for every provider and model), said as such: "12,888 of the
     * 300,000 tokens this job may use, about $0.05 of $1.16 at Claude Sonnet prices"
     */
    public function getAiUseText(): string
    {
        $job = $this->getJob();
        if ($job === null) {
            return '';
        }
        $maxLength = $this->editableText()?->rules->maxLength;
        $used = number_format($job->aiTokensUsed);
        if ($maxLength === null) {
            return (string)__('%1 tokens', $used);
        }
        $usedCost = number_format($job->aiTokensUsed === 0 ? 0 : max(0.01, TextJobPlan::costOf($job->aiTokensUsed, $maxLength)), 2);

        return $job->aiTokenBudget === null
            ? (string)__('%1 tokens, about $%2 at Claude Sonnet prices', $used, $usedCost)
            : (string)__(
                '%1 of the %2 tokens this job may use, about $%3 of $%4 at Claude Sonnet prices',
                $used,
                number_format($job->aiTokenBudget),
                $usedCost,
                number_format(max(0.01, TextJobPlan::costOf($job->aiTokenBudget, $maxLength)), 2)
            );
    }

    private function editableText(): ?EditableText
    {
        $job = $this->getJob();
        $this->editableText ??= [$job === null ? null : $this->proposalEditor->editableText($job)];

        return $this->editableText[0];
    }

    public function getItemDirectAction(int $itemId, string $operation): string
    {
        return JobActionButton::json(JobActionButton::inBackground(JobActionButton::options(
            $this->getUrl('mago/jobs/control'),
            ['id' => $this->getJob()?->id, 'item_id' => $itemId, 'operation' => $operation]
        )));
    }

    /**
     * Whether a rejection can still be taken back: while the job waits for approvals, or is done
     * because the last one was rejected
     */
    public function canUndoRejection(): bool
    {
        return in_array($this->getJob()?->status, [JobStatus::Paused, JobStatus::Queued, JobStatus::Running, JobStatus::Completed], true);
    }

    /**
     * Taking back a rejection in an undo job brings the old value back into play; "Undo" there would
     * read as undoing the undo
     */
    public function getUndoRejectionLabel(): string
    {
        return $this->getUndoneJob() !== null ? (string)__('Bring back') : (string)__('Undo');
    }

    private function isWrittenStatus(string $status): bool
    {
        return in_array(ItemStatus::tryFrom($status), [ItemStatus::Applied, ItemStatus::Checked, ItemStatus::Unverified], true);
    }

    private function isWaitingStatus(string $status): bool
    {
        return in_array(ItemStatus::tryFrom($status), [ItemStatus::Proposed, ItemStatus::Approved], true);
    }

    /**
     * The job this one undoes, if it is an undo job: it was created by an admin, not approved yet
     *
     * @return array{id: int, url: string}|null
     */
    public function getUndoneJob(): ?array
    {
        $jobId = $this->getJob()?->definition[ProductUpdateJobHandler::REVERT_OF] ?? null;

        return is_numeric($jobId) ? ['id' => (int)$jobId, 'url' => $this->getUrl('mago/jobs/view', ['id' => (int)$jobId])] : null;
    }

    /**
     * The automation that started this job, if one did
     *
     * @return array{name: string, url: string}|null
     */
    public function getAutomationOrigin(): ?array
    {
        $origin = $this->getJob()?->definition[UnattendedChanges::ORIGIN] ?? null;
        if (!is_array($origin) || !isset($origin['id'])) {
            return null;
        }

        return [
            'name' => (string)($origin['name'] ?? ''),
            'url' => $this->getUrl('mago/automations/view', ['id' => (int)$origin['id']]),
        ];
    }

    public function getChangeLogUrl(): string
    {
        return $this->getUrl('mago/changelog/index', ['job_id' => $this->getJob()?->id]);
    }

    public function getConversationUrl(): ?string
    {
        $conversationId = $this->getJob()?->conversationId;

        return $conversationId === null ? null : $this->getUrl('mago/conversations/view', ['id' => $conversationId]);
    }

    public function getRefreshSeconds(): int
    {
        return self::REFRESH_SECONDS;
    }
}
