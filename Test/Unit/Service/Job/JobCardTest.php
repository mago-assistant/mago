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
use MagoAssistant\Mago\Service\Job\JobCard;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeBackendUrl;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The job card in the chat says how far a job got and what the admin has to do next
 */
final class JobCardTest extends TestCase
{
    private FakeJobStore $store;
    private JobCard $card;
    private int $jobId;

    protected function setUp(): void
    {
        $this->store = new FakeJobStore();
        $this->card = new JobCard($this->store, $this->store, new FakeBackendUrl());
        $this->jobId = $this->store->create(new NewJob(
            'fake_update',
            7,
            'Meta descriptions for Bags',
            [],
            [new NewJobItem('product', '1'), new NewJobItem('product', '2'), new NewJobItem('product', '3'), new NewJobItem('product', '4')]
        ));
    }

    #[Test]
    public function itKeepsFollowingAJobThatIsStillRunning(): void
    {
        $this->store->saveOutcome(1, ItemOutcome::applied([]));
        $this->store->changeStatus($this->jobId, JobStatus::Running);

        $card = $this->card->forJob($this->jobId);

        self::assertTrue($card['is_moving'] ?? false);
        self::assertSame(25, $card['percentage']);
        self::assertSame('1 of 4 products processed (25%)', $card['text']);
        self::assertSame('Open the job', $card['action']);
        self::assertSame('https://shop.test/admin/mago/jobs/view/id/' . $this->jobId . '/', $card['url']);
    }

    #[Test]
    public function aJobForLaterOffersToOpenItNotToSeeChangesItHasNotMade(): void
    {
        $this->store->changeStatus($this->jobId, JobStatus::Scheduled);

        self::assertSame('Open the job', $this->card->forJob($this->jobId)['action'] ?? null);
    }

    #[Test]
    public function itAsksTheAdminToReviewWhenChangesWaitForApproval(): void
    {
        foreach ([1, 2, 3, 4] as $itemId) {
            $this->store->saveOutcome($itemId, ItemOutcome::proposed([new FieldChange('meta_description', null, 'Text')]));
        }
        $this->store->changeStatus($this->jobId, JobStatus::Paused, '4 changes are ready for your review.');

        $card = $this->card->forJob($this->jobId);

        self::assertFalse($card['is_moving'] ?? true);
        self::assertSame('waiting_for_approval', $card['status']);
        self::assertSame('Review and approve 4 changes', $card['action']);
        self::assertSame(0, $card['percentage']);
        self::assertSame(100, $card['prepared_percentage']);
        self::assertSame('All 4 changes are ready: 4 waiting for your approval, 0 saved.', $card['text']);
        self::assertSame('', $card['message']);
    }

    #[Test]
    public function aJobForOneProductSpeaksOfOneProduct(): void
    {
        $jobId = $this->store->create(new NewJob('fake_update', 7, 'One bag', [], [new NewJobItem('product', '1')]));
        $this->store->changeStatus($jobId, JobStatus::Running);
        $running = $this->card->forJob($jobId)['text'] ?? '';
        $itemId = $this->store->itemsWithStatus($jobId, ItemStatus::Pending, 1)[0]->id;
        $this->store->saveOutcome($itemId, ItemOutcome::proposed([new FieldChange('meta_description', null, 'Text')]));
        $this->store->changeStatus($jobId, JobStatus::Paused);

        $waiting = $this->card->forJob($jobId)['text'] ?? '';

        self::assertSame('0 of 1 product processed (0%)', $running);
        self::assertSame('The change is ready: 1 waiting for your approval, 0 saved.', $waiting);
    }

    #[Test]
    public function itSaysNothingAboutAJobThatDoesNotExist(): void
    {
        self::assertNull($this->card->forJob($this->jobId + 1));
    }
}
