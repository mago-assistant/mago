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
use MagoAssistant\Mago\Service\Job\ChangeSummary;
use MagoAssistant\Mago\Service\Job\JobControl;
use MagoAssistant\Mago\Service\Job\JobDisplayStatus;
use MagoAssistant\Mago\Service\Job\JobProgress;
use MagoAssistant\Mago\Service\Job\JobSummary;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductHtml;

/**
 * The page of one background job: what it does, how far it got, what needs the admin, and the
 * outcome per item with the values before and after.
 */
class View extends Template
{
    public const REFRESH_SECONDS = 10;

    /** Lengths search engines show, to count a written meta text against */
    private const COUNTED_FIELDS = ['meta_title' => 70, 'meta_description' => 160];
    private const PRODUCT_ENTITY = 'product';

    private ?Job $job = null;

    private ?bool $mayApprove = null;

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
        $order = [
            ItemStatus::Proposed, ItemStatus::Failed, ItemStatus::Unverified, ItemStatus::Applied, ItemStatus::Checked,
            ItemStatus::Rejected, ItemStatus::Skipped, ItemStatus::NotStarted, ItemStatus::Approved, ItemStatus::Pending, ItemStatus::Running,
        ];
        $lines = [];
        foreach ($order as $status) {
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
     * "142 / 160 characters" for fields search engines cut off, with whether it is too long
     *
     * @return array{text: string, isTooLong: bool}|null
     */
    public function getLengthNote(string $field, ?string $value): ?array
    {
        $limit = self::COUNTED_FIELDS[$field] ?? null;
        if ($limit === null || $value === null) {
            return null;
        }

        $length = mb_strlen($value);

        return $length > $limit
            ? ['text' => (string)__('%1 / %2 characters, too long', $length, $limit), 'isTooLong' => true]
            : ['text' => (string)__('%1 / %2 characters', $length, $limit), 'isTooLong' => false];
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
    public function getNewValueLabel(string $status): string
    {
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
