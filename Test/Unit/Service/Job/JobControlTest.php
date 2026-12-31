<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Job;

use MagoAssistant\Mago\Api\Job\FieldChange;
use MagoAssistant\Mago\Api\Job\ItemOutcome;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Api\Job\NewJob;
use MagoAssistant\Mago\Api\Job\NewJobItem;
use MagoAssistant\Mago\Service\Job\JobControl;
use MagoAssistant\Mago\Service\Job\JobStatusMessage;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobStore;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobStarter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class JobControlTest extends TestCase
{
    private FakeJobStore $store;
    private JobControl $control;
    private FakeJobStarter $starter;
    private int $jobId;

    protected function setUp(): void
    {
        $this->store = new FakeJobStore();
        $this->starter = new FakeJobStarter();
        $this->control = new JobControl($this->store, $this->store, new JobStatusMessage(), $this->starter);
        $this->jobId = $this->store->create(new NewJob(
            'fake_update',
            7,
            'Disable products',
            [],
            [new NewJobItem('product', '1'), new NewJobItem('product', '2'), new NewJobItem('product', '3')]
        ));
    }

    #[Test]
    public function resumingWhileChangesWaitForApprovalGoesOnWithTheRestAndKeepsThem(): void
    {
        $this->store->saveOutcome(1, ItemOutcome::proposed([new FieldChange('meta_description', null, 'A bag.')], 0));
        $this->store->changeStatus($this->jobId, JobStatus::Running);
        $this->control->pause($this->jobId);

        self::assertTrue($this->control->resume($this->jobId));

        self::assertSame(JobStatus::Queued, $this->store->getById($this->jobId)?->status);
        self::assertSame(ItemStatus::Proposed, $this->store->itemStatus(1));
        self::assertSame(ItemStatus::Pending, $this->store->itemStatus(2));
        self::assertSame([$this->jobId], $this->starter->started());
    }

    #[Test]
    public function itPausesAndResumesAQueuedJob(): void
    {
        self::assertTrue($this->control->pause($this->jobId));
        self::assertSame(JobStatus::Paused, $this->store->getById($this->jobId)?->status);

        self::assertTrue($this->control->resume($this->jobId));

        self::assertSame(JobStatus::Queued, $this->store->getById($this->jobId)?->status);
    }

    #[Test]
    public function itCannotPauseAFinishedJob(): void
    {
        $this->store->changeStatus($this->jobId, JobStatus::Completed);

        self::assertFalse($this->control->pause($this->jobId));
        self::assertSame(JobStatus::Completed, $this->store->getById($this->jobId)?->status);
    }

    #[Test]
    public function itCancelsAJobAndMarksTheItemsItNeverReachedAsNotStarted(): void
    {
        $this->store->saveOutcome(1, ItemOutcome::applied([]));

        self::assertTrue($this->control->cancel($this->jobId));

        self::assertSame(JobStatus::Cancelled, $this->store->getById($this->jobId)?->status);
        self::assertSame(ItemStatus::Applied, $this->store->itemStatus(1));
        self::assertSame(ItemStatus::NotStarted, $this->store->itemStatus(2));
        self::assertSame(['applied' => 1, 'not_started' => 2], $this->store->counters($this->jobId));
    }

    #[Test]
    public function itRetriesOnlyTheFailedItemsOfACompletedJob(): void
    {
        $this->store->saveOutcome(1, ItemOutcome::applied([]));
        $this->store->saveOutcome(2, ItemOutcome::failed('Price must be positive'));
        $this->store->saveOutcome(3, ItemOutcome::unverified('Interrupted'));
        $this->store->changeStatus($this->jobId, JobStatus::Completed);

        self::assertSame(1, $this->control->retryFailed($this->jobId));

        self::assertSame(JobStatus::Queued, $this->store->getById($this->jobId)?->status);
        self::assertSame(ItemStatus::Pending, $this->store->itemStatus(2));
        self::assertSame(ItemStatus::Unverified, $this->store->itemStatus(3));
    }

    #[Test]
    public function itRejectsOneProposalAndKeepsTheOthersWaiting(): void
    {
        $this->givenProposals();

        self::assertTrue($this->control->rejectProposal($this->jobId, 2, 'michiel'));

        self::assertSame(ItemStatus::Rejected, $this->store->itemStatus(2));
        self::assertSame('Rejected by michiel, not saved.', $this->store->itemMessage(2));
        self::assertSame(ItemStatus::Proposed, $this->store->itemStatus(1));
        self::assertSame(JobStatus::Paused, $this->store->getById($this->jobId)?->status);
        self::assertStringStartsWith('2 changes are ready for your review.', $this->store->getById($this->jobId)->statusMessage);
        self::assertSame(2, $this->control->approveProposals($this->jobId));
    }

    #[Test]
    public function itApprovesOneProposalAndLeavesTheOthersWaiting(): void
    {
        $this->givenProposals();

        self::assertTrue($this->control->approveProposal($this->jobId, 2, 'michiel'));

        self::assertSame(ItemStatus::Approved, $this->store->itemStatus(2));
        self::assertSame(ItemStatus::Proposed, $this->store->itemStatus(1));
        self::assertSame(JobStatus::Queued, $this->store->getById($this->jobId)?->status);
        self::assertTrue($this->control->approveProposal($this->jobId, 3, 'michiel'));
        self::assertFalse($this->control->approveProposal($this->jobId, 2, 'michiel'));
        self::assertSame([$this->jobId, $this->jobId], $this->starter->started());
    }

    #[Test]
    public function itProposesARejectedChangeAgainWhenTheRejectionIsUndone(): void
    {
        $this->givenProposals();
        $this->control->rejectProposal($this->jobId, 2, 'michiel');

        self::assertTrue($this->control->undoRejection($this->jobId, 2));

        self::assertSame(ItemStatus::Proposed, $this->store->itemStatus(2));
        self::assertStringStartsWith('3 changes are ready for your review.', $this->store->getById($this->jobId)?->statusMessage);
        self::assertFalse($this->control->undoRejection($this->jobId, 2));
    }

    #[Test]
    public function itReopensACompletedJobWhenItsLastRejectionIsUndone(): void
    {
        $this->givenProposals();
        array_map(fn (int $itemId): bool => $this->control->rejectProposal($this->jobId, $itemId, 'michiel'), [1, 2, 3]);

        self::assertTrue($this->control->undoRejection($this->jobId, 3));

        self::assertSame(JobStatus::Paused, $this->store->getById($this->jobId)?->status);
        self::assertSame(ItemStatus::Proposed, $this->store->itemStatus(3));
    }

    #[Test]
    public function cancellingAJobUnderReviewRejectsTheWaitingChangesWithoutAWayBack(): void
    {
        $this->givenProposals();

        $this->control->cancel($this->jobId);

        self::assertSame(ItemStatus::Rejected, $this->store->itemStatus(1));
        self::assertSame('Thrown away when the job was cancelled. Nothing was saved.', $this->store->itemMessage(1));
        self::assertFalse($this->control->undoRejection($this->jobId, 1));
    }

    #[Test]
    public function anExpiredProposalCannotBeBroughtBack(): void
    {
        $this->givenProposals();

        $expired = $this->control->expireProposals($this->jobId, 1);

        self::assertSame(3, $expired);
        self::assertFalse($this->control->undoRejection($this->jobId, 1));
        self::assertSame(ItemStatus::Expired, $this->store->itemStatus(1));
        self::assertSame('Nobody approved this within 1 day, so it expired and was not saved.', $this->store->itemMessage(1));
        self::assertSame(JobStatus::Completed, $this->store->getById($this->jobId)?->status);
    }

    #[Test]
    public function aScheduledJobCanBeCancelledBeforeItStarts(): void
    {
        $jobId = $this->store->create(new NewJob('fake_update', 7, 'Later', [], [new NewJobItem('product', '1')], startsAt: new \DateTimeImmutable('+1 day')));

        self::assertTrue($this->control->cancel($jobId));
        self::assertSame(JobStatus::Cancelled, $this->store->getById($jobId)?->status);
    }

    #[Test]
    public function itCompletesTheJobWhenTheLastProposalIsRejected(): void
    {
        $this->givenProposals();

        array_map(fn (int $itemId): bool => $this->control->rejectProposal($this->jobId, $itemId, 'michiel'), [1, 2, 3]);

        self::assertSame(JobStatus::Completed, $this->store->getById($this->jobId)?->status);
    }

    #[Test]
    public function itRejectsNothingThatIsNotAProposalOfThisJob(): void
    {
        $this->store->saveOutcome(1, ItemOutcome::applied([]));

        self::assertFalse($this->control->rejectProposal($this->jobId, 1, 'michiel'));
        self::assertFalse($this->control->rejectProposal($this->jobId + 1, 2, 'michiel'));
    }

    #[Test]
    public function itMarksAnItemThatNeedsCheckingAsChecked(): void
    {
        $this->store->saveOutcome(3, ItemOutcome::unverified('Interrupted'));

        self::assertTrue($this->control->markChecked($this->jobId, 3, 'michiel'));

        self::assertSame(ItemStatus::Checked, $this->store->itemStatus(3));
        self::assertSame('Checked by michiel.', $this->store->itemMessage(3));
    }

    #[Test]
    public function itClearsTheMessageOfAFinishedJobOnceTheLastProductIsChecked(): void
    {
        $this->store->saveOutcome(1, ItemOutcome::applied([]));
        $this->store->saveOutcome(2, ItemOutcome::applied([]));
        $this->store->saveOutcome(3, ItemOutcome::unverified('Interrupted'));
        $this->store->changeStatus($this->jobId, JobStatus::Completed, '1 product needs checking.');

        $this->control->markChecked($this->jobId, 3, 'michiel');

        self::assertSame('', $this->store->getById($this->jobId)?->statusMessage);
    }

    private function givenProposals(): void
    {
        foreach ([1, 2, 3] as $itemId) {
            $this->store->saveOutcome($itemId, ItemOutcome::proposed([new FieldChange('meta_title', null, 'Title')]));
        }
        $this->store->changeStatus($this->jobId, JobStatus::Paused);
    }

    #[Test]
    public function itRetriesOneFailedProductAndLeavesTheOtherFailuresAlone(): void
    {
        $this->store->saveOutcome(1, ItemOutcome::failed('Price must be positive'));
        $this->store->saveOutcome(2, ItemOutcome::failed('Price must be positive'));
        $this->store->saveOutcome(3, ItemOutcome::applied([]));
        $this->store->changeStatus($this->jobId, JobStatus::Completed);

        self::assertTrue($this->control->retryItem($this->jobId, 2));
        self::assertFalse($this->control->retryItem($this->jobId, 3), 'Only a failed product can be retried');

        self::assertSame(JobStatus::Queued, $this->store->getById($this->jobId)?->status);
        self::assertSame(ItemStatus::Pending, $this->store->itemStatus(2));
        self::assertSame(ItemStatus::Failed, $this->store->itemStatus(1));
    }

    #[Test]
    public function itRetriesNothingOnceTheJobUsedUpItsAiBudget(): void
    {
        $jobId = $this->store->create(new NewJob('fake_update', 7, 'Texts', [], [new NewJobItem('product', '1')], null, null, 1000));
        $item = $this->store->itemsWithStatus($jobId, ItemStatus::Pending, 1)[0];
        $this->store->saveOutcome($item->id, ItemOutcome::failed('Too long'));
        $this->store->addAiTokens($jobId, 1000);
        $this->store->changeStatus($jobId, JobStatus::Completed);

        self::assertFalse($this->control->retryItem($jobId, $item->id));
        self::assertSame(0, $this->control->retryFailed($jobId));
        self::assertSame(ItemStatus::Failed, $this->store->itemStatus($item->id));
    }

    #[Test]
    public function itRetriesNothingWhileTheJobIsStillRunning(): void
    {
        $this->store->saveOutcome(2, ItemOutcome::failed('Price must be positive'));
        $this->store->markRunning($this->jobId);

        self::assertSame(0, $this->control->retryFailed($this->jobId));
        self::assertSame(ItemStatus::Failed, $this->store->itemStatus(2));
    }
}
