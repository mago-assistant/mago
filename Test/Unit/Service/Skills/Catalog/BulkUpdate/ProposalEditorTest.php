<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Api\Job\FieldChange;
use MagoAssistant\Mago\Api\Job\ItemOutcome;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\NewJob;
use MagoAssistant\Mago\Api\Job\NewJobItem;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\AttributeValues;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\BulkUpdateException;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductUpdateJobHandler;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProposalEditor;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\TextGenerationStep;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\UpdatePlanner;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAttributeCatalog;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobStore;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeProductCatalog;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeProductFacts;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeTextWriter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\StoreValueClearer;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeStoreValues;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ChangeLabels;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeCategoryNames;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeStoreManager;

final class ProposalEditorTest extends TestCase
{
    private FakeJobStore $store;
    private ProposalEditor $editor;
    private int $jobId;
    private int $itemId;

    protected function setUp(): void
    {
        $catalog = (new FakeProductCatalog())->withProduct(1, 'BAG-1', ['meta_description' => null]);
        $this->store = new FakeJobStore();
        $this->editor = new ProposalEditor(
            $this->store,
            new TextGenerationStep(new AttributeValues(new FakeAttributeCatalog()), $catalog, new UpdatePlanner($catalog), new FakeProductFacts(), new FakeTextWriter(), new StoreValueClearer(new FakeStoreValues(), $catalog, new ChangeLabels(new FakeAttributeCatalog(), new FakeCategoryNames(), new FakeStoreManager())))
        );
        $this->jobId = $this->store->create(new NewJob(
            ProductUpdateJobHandler::TYPE,
            7,
            'Meta descriptions',
            ['change' => ['generate_text' => ['attribute' => 'meta_description', 'instructions' => 'Short', 'review' => true, 'max_length' => 60]]],
            [new NewJobItem(ProductUpdateJobHandler::ENTITY_TYPE, '1')]
        ));
        $this->itemId = $this->store->itemsWithStatus($this->jobId, ItemStatus::Pending, 1)[0]->id;
        $this->store->saveOutcome($this->itemId, ItemOutcome::proposed([new FieldChange('meta_description', null, 'A sturdy bag.')]));
    }

    #[Test]
    public function itProposesTheAdminsOwnTextInsteadAndKeepsWaitingForApproval(): void
    {
        $this->editor->edit($this->job(), $this->itemId, 'A sturdy bag for every day.', 'michiel');

        self::assertSame(['meta_description' => 'A sturdy bag for every day.'], $this->store->itemPayload($this->itemId)['proposal']);
        self::assertSame(ItemStatus::Proposed, $this->store->itemStatus($this->itemId));
        self::assertSame('Edited by michiel.', $this->store->itemMessage($this->itemId));
    }

    #[Test]
    public function itRefusesATextThatBreaksTheRulesOfTheJob(): void
    {
        $this->expectException(BulkUpdateException::class);
        $this->expectExceptionMessage('more than the 60 this job allows');

        $this->editor->edit($this->job(), $this->itemId, str_repeat('A sturdy bag. ', 6), 'michiel');
    }

    #[Test]
    public function itRefusesAnEmptyText(): void
    {
        $this->expectException(BulkUpdateException::class);
        $this->expectExceptionMessage('The text is empty');

        $this->editor->edit($this->job(), $this->itemId, '  ', 'michiel');
    }

    #[Test]
    public function itRefusesAChangeThatNoLongerWaits(): void
    {
        $this->store->moveItem($this->jobId, $this->itemId, ItemStatus::Proposed, ItemStatus::Approved, '');

        $this->expectException(BulkUpdateException::class);
        $this->expectExceptionMessage('no longer waits for approval');

        $this->editor->edit($this->job(), $this->itemId, 'A sturdy bag for every day.', 'michiel');
    }

    #[Test]
    public function itTellsWhichFieldMayBeEditedAndHowLong(): void
    {
        $editable = $this->editor->editableText($this->job());

        self::assertSame('meta_description', $editable?->field);
        self::assertSame(60, $editable->rules->maxLength);
    }

    private function job(): Job
    {
        return $this->store->getById($this->jobId) ?? throw new \LogicException('No job');
    }
}
