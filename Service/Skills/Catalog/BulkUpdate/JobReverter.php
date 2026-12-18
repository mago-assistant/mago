<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Api\Job\FieldChange;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\NewJob;
use MagoAssistant\Mago\Api\Job\NewJobItem;
use MagoAssistant\Mago\Model\ChangeLog\AppliedChange;
use MagoAssistant\Mago\Model\ChangeLog\AppliedChangesInterface;
use MagoAssistant\Mago\Model\Job\JobItemRepository;
use MagoAssistant\Mago\Model\Job\UndoJobsInterface;
use MagoAssistant\Mago\Service\Job\JobRejectedException;
use MagoAssistant\Mago\Service\Job\JobScheduler;
use MagoAssistant\Mago\Service\Job\JobSummary;

/**
 * Undoes a finished product update by making a new job that puts back the values from before it. The
 * new job only proposes: nothing changes until an admin approved it. A product changed again since the
 * job is left out, so an edit made after it is never overwritten. Store view values come back as they
 * were: removed ones are put back, pinned ones follow the default again. Tier prices are not put back;
 * the new job says so.
 */
class JobReverter
{
    private const CATEGORIES_FIELD = 'categories';
    private const MAX_TITLE_LENGTH = 255;

    public function __construct(
        private readonly AppliedChangesInterface $appliedChanges,
        private readonly JobScheduler $jobScheduler,
        private readonly ChangedSince $changedSince,
        private readonly UndoJobsInterface $undoJobs
    ) {
    }

    /**
     * An undo job made earlier that still waits, so a second click opens it instead of making another
     */
    public function openUndoJob(Job $job): ?int
    {
        return $this->undoJobs->openUndoJobOf($job->id);
    }

    public function canRevert(Job $job): bool
    {
        return $job->type === ProductUpdateJobHandler::TYPE && $job->status->isFinished();
    }

    /**
     * @return int The new job, which waits for approval
     * @throws BulkUpdateException When the job saved nothing that can be put back
     * @throws JobRejectedException When the admin may not run it or it is too big
     */
    public function revert(Job $job, int $adminUserId): int
    {
        if (!$this->canRevert($job)) {
            throw BulkUpdateException::because((string)__('Only a finished product update can be undone.'));
        }

        $applied = $this->appliedChanges->forJob($job->id);
        $isAsLeft = array_map($this->isAsJobLeftIt(...), $applied);
        $changedAgain = array_values(array_filter($applied, static fn (int $index): bool => !$isAsLeft[$index], ARRAY_FILTER_USE_KEY));
        $items = array_values(array_filter(array_map(
            $this->item(...),
            array_values(array_filter($applied, static fn (int $index): bool => $isAsLeft[$index], ARRAY_FILTER_USE_KEY))
        )));
        if ($items === []) {
            throw BulkUpdateException::because($changedAgain === []
                ? (string)__('This job saved no change that can be put back.')
                : (string)__('Every product this job changed was changed again since, so nothing is put back. Change them by hand if needed.'));
        }

        return $this->jobScheduler->queue(new NewJob(
            ProductUpdateJobHandler::TYPE,
            $adminUserId,
            mb_substr((string)__('Undo job #%1: %2', $job->id, $this->originalTitle($job->title)), 0, self::MAX_TITLE_LENGTH),
            [ProductUpdateJobHandler::REVERT_OF => $job->id, JobSummary::KEY => $this->summary($job, $applied, count($items), $changedAgain)],
            $items,
            null,
            null,
            null,
            true
        ));
    }

    /**
     * Whether the product still holds what the job wrote, in every field the job changed
     */
    private function isAsJobLeftIt(AppliedChange $applied): bool
    {
        return $this->changedSince->isAsLeft((int)$applied->entityRef, $applied->storeId, $applied->changes);
    }

    private function item(AppliedChange $applied): ?NewJobItem
    {
        $reversible = array_values(array_filter(
            $applied->changes,
            static fn (FieldChange $change): bool => $change->field !== ChangeLabels::TIER_PRICES_FIELD
        ));
        if ($reversible === []) {
            return null;
        }

        $values = [];
        $categories = null;
        $storeWrites = [];
        foreach ($reversible as $change) {
            match (true) {
                $change->field === self::CATEGORIES_FIELD => $categories = [
                    'mode' => CategoryChange::MODE_REPLACE,
                    'category_ids' => array_map('intval', array_filter(explode(',', (string)$change->oldValue))),
                ],
                ChangedSince::isRemovedStoreValue($change) => $storeWrites[] = ['attribute' => $change->field, 'store_id' => $change->storeId, 'value' => $change->oldValue],
                $change->isOldInherited => $storeWrites[] = ['attribute' => $change->field, 'store_id' => $change->storeId, 'value' => null],
                default => $values[$change->field] = $change->oldValue,
            };
        }

        return new NewJobItem(
            ProductUpdateJobHandler::ENTITY_TYPE,
            $applied->entityRef,
            array_filter([
                ProductUpdateJobHandler::REVERT_VALUES => $values,
                ProductUpdateJobHandler::ITEM_CATEGORIES => $categories,
                ProductUpdateJobHandler::ITEM_STORE_ID => $applied->storeId,
                ProductUpdateJobHandler::REVERT_EXPECTED => array_map(static fn (FieldChange $change): array => $change->toArray(), $reversible),
                StoreValueClearer::STORE_WRITES => $storeWrites,
                JobItemRepository::PROPOSAL => $values,
                JobItemRepository::PROPOSED_CHANGES => array_map(
                    fn (FieldChange $change): array => $this->undoneChange($change)->toArray(),
                    $reversible
                ),
            ], static fn (mixed $value): bool => $value !== null && $value !== []),
            $applied->label
        );
    }

    /**
     * What undoing the change does, as the job page shows it: a removed store view value comes back,
     * a pinned one follows the default again (no value), anything else gets its old value
     */
    private function undoneChange(FieldChange $change): FieldChange
    {
        return match (true) {
            ChangedSince::isRemovedStoreValue($change) => new FieldChange($change->field, null, $change->oldValue, $change->storeId),
            $change->isOldInherited => new FieldChange($change->field, $change->newValue, null, $change->storeId),
            default => new FieldChange($change->field, $change->newValue, $change->oldValue, $change->storeId),
        };
    }

    /**
     * @param list<AppliedChange> $applied
     * @param list<AppliedChange> $changedAgain
     * @return list<string>
     */
    private function summary(Job $job, array $applied, int $itemCount, array $changedAgain): array
    {
        $withTierPrices = array_filter(
            $applied,
            static fn (AppliedChange $change): bool => array_filter(
                $change->changes,
                static fn (FieldChange $fieldChange): bool => $fieldChange->field === ChangeLabels::TIER_PRICES_FIELD
            ) !== []
        );
        return array_values(array_filter([
            (string)($itemCount === 1
                ? __('Puts back the values 1 product had before job #%1.', $job->id)
                : __('Puts back the values %1 products had before job #%2.', $itemCount, $job->id)),
            $changedAgain === [] ? null : (string)__(
                'Left out because they were changed again after job #%1: %2. Change them by hand if needed.',
                $job->id,
                $this->names($changedAgain)
            ),
            $withTierPrices === [] ? null : (string)__('Tier prices are not put back: change them by hand for %1.', $this->names($withTierPrices)),
        ]));
    }

    /**
     * @param array<int, AppliedChange> $changes
     */
    private function names(array $changes): string
    {
        return implode(', ', array_map(
            static fn (AppliedChange $change): string => $change->label !== '' ? $change->label : '#' . $change->entityRef,
            $changes
        ));
    }

    /**
     * The title of what was changed first: undoing an undo says "Undo job #12: Meta titles", not
     * "Undo job #12: Undo job #11: Meta titles"
     */
    private function originalTitle(string $title): string
    {
        return (string)preg_replace('/^(Undo job #\d+: )+/', '', $title);
    }
}
