<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\JobItem;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\AttributeValues;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\BulkUpdateException;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductChange;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\TextGenerationStep;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\UpdatePlanner;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAttributeCatalog;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeProductCatalog;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeProductFacts;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeTextWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\StoreValueClearer;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeStoreValues;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ChangeLabels;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeCategoryNames;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeStoreManager;

final class TextGenerationStepTest extends TestCase
{
    private const ADMIN_USER_ID = 7;

    private FakeProductCatalog $catalog;
    private FakeTextWriter $writer;
    private TextGenerationStep $step;

    protected function setUp(): void
    {
        $this->catalog = (new FakeProductCatalog())
            ->withProduct(1, 'BAG-1', ['meta_description' => null])
            ->withProduct(2, 'BAG-2', ['meta_description' => 'Our best bag.']);
        $this->writer = new FakeTextWriter();
        $this->step = new TextGenerationStep(
            new AttributeValues(new FakeAttributeCatalog()),
            $this->catalog,
            new UpdatePlanner($this->catalog),
            new FakeProductFacts(),
            $this->writer,
            new StoreValueClearer(new FakeStoreValues(), $this->catalog, new ChangeLabels(new FakeAttributeCatalog(), new FakeCategoryNames(), new FakeStoreManager()))
        );
    }

    #[Test]
    public function itSavesACheckedTextAndCountsItsTokens(): void
    {
        $outcome = $this->step->process(self::ADMIN_USER_ID, $this->item(1), $this->change());

        self::assertSame(ItemStatus::Applied, $outcome->status);
        self::assertSame(250, $outcome->aiTokens);
        self::assertSame('A sturdy bag for every day.', $this->catalog->value(1, 'meta_description'));
        self::assertSame([['name' => 'Product 1']], $this->writer->products());
    }

    #[Test]
    public function itKeepsExistingTextWithoutAskingTheAi(): void
    {
        $outcome = $this->step->process(self::ADMIN_USER_ID, $this->item(2), $this->change());

        self::assertSame(ItemStatus::Skipped, $outcome->status);
        self::assertSame([], $this->writer->products());
        self::assertSame('Our best bag.', $this->catalog->value(2, 'meta_description'));
    }

    #[Test]
    public function itReplacesExistingTextWhenAskedTo(): void
    {
        $this->step->process(self::ADMIN_USER_ID, $this->item(2), $this->change(['overwrite' => true]));

        self::assertSame('A sturdy bag for every day.', $this->catalog->value(2, 'meta_description'));
    }

    #[Test]
    #[DataProvider('brokenTexts')]
    public function itSavesNothingWhenTheTextStillBreaksARuleAfterASecondTry(string $text, string $language, string $reason): void
    {
        $this->writer->answering($text, $language);

        $outcome = $this->step->process(self::ADMIN_USER_ID, $this->item(1), $this->change());

        self::assertSame(ItemStatus::Failed, $outcome->status);
        self::assertStringContainsString($reason, $outcome->message);
        self::assertStringContainsString('could not fix that in a second try', $outcome->message);
        self::assertCount(1, $this->writer->problems());
        self::assertSame(500, $outcome->aiTokens);
        self::assertSame($text, $outcome->changes[0]->newValue);
        self::assertNull($this->catalog->value(1, 'meta_description'));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function brokenTexts(): array
    {
        return [
            'too long' => [str_repeat('a', 161), 'en', 'more than the 160 this job allows'],
            'wrong language' => ['Een stevige tas voor elke dag.', 'nl', 'not in the store view\'s language'],
            'html' => ['A <b>sturdy</b> bag.', 'en', 'has HTML'],
            'ai talk' => ['As an AI I cannot see this product.', 'en', 'placeholder or a message from the AI'],
            'empty' => ['  ', 'en', 'returned no text'],
        ];
    }

    #[Test]
    public function itAllowsSimpleHtmlInADescriptionButNoLinks(): void
    {
        $this->writer->answering('<p>A <strong>sturdy</strong> bag.</p><ul><li>Water resistant</li></ul>');
        $allowed = $this->step->process(self::ADMIN_USER_ID, $this->item(1), $this->change(['attribute' => 'description']));

        $this->writer->answering('<p>See <a href="https://example.com">here</a>.</p>');
        $refused = $this->step->process(self::ADMIN_USER_ID, $this->item(1), $this->change(['attribute' => 'description', 'overwrite' => true]));

        self::assertSame(ItemStatus::Applied, $allowed->status);
        self::assertSame(ItemStatus::Failed, $refused->status);
    }

    #[Test]
    public function itProposesTheTextInsteadOfSavingItWhenReviewIsAsked(): void
    {
        $outcome = $this->step->process(self::ADMIN_USER_ID, $this->item(1), $this->change(['review' => true]));

        self::assertSame(ItemStatus::Proposed, $outcome->status);
        self::assertSame('A sturdy bag for every day.', $outcome->changes[0]->newValue);
        self::assertNull($this->catalog->value(1, 'meta_description'));
    }

    #[Test]
    public function itSavesAnApprovedProposalWithoutAskingTheAiAgain(): void
    {
        $item = new JobItem(1, 1, 'product', '1', ['proposal' => ['meta_description' => 'Approved text.']], ItemStatus::Running);

        $outcome = $this->step->process(self::ADMIN_USER_ID, $item, $this->change(['review' => true]));

        self::assertSame(ItemStatus::Applied, $outcome->status);
        self::assertSame(0, $outcome->aiTokens);
        self::assertSame([], $this->writer->products());
        self::assertSame('Approved text.', $this->catalog->value(1, 'meta_description'));
    }

    #[Test]
    public function itAsksTheAiToFixATextThatIsTooLongAndSavesTheFixedOne(): void
    {
        $this->writer->answering(str_repeat('a', 156))->answeringOnRevision('A roomy bag for the gym and travel.');

        $outcome = $this->step->process(self::ADMIN_USER_ID, $this->item(1), $this->change(['max_length' => 155]));

        self::assertSame(ItemStatus::Applied, $outcome->status);
        self::assertSame(['The text has 156 characters, more than the 155 this job allows.'], $this->writer->problems());
        self::assertSame('A roomy bag for the gym and travel.', $this->catalog->value(1, 'meta_description'));
        self::assertSame(500, $outcome->aiTokens);
    }

    #[Test]
    public function itFailsTheItemWhenTheAiGivesNoUsableAnswer(): void
    {
        $this->writer->givenNoUsableAnswer('The AI did not answer in the expected format.');

        $outcome = $this->step->process(self::ADMIN_USER_ID, $this->item(1), $this->change());

        self::assertSame(ItemStatus::Failed, $outcome->status);
        self::assertSame('The AI did not answer in the expected format.', $outcome->message);
    }

    #[Test]
    public function itRefusesAnAttributeThatIsNotText(): void
    {
        $this->expectException(BulkUpdateException::class);
        $this->expectExceptionMessage('"color" is not a text attribute');

        $this->step->rules($this->change(['attribute' => 'color'])->textGeneration ?? self::fail(), 0);
    }

    /**
     * @param array<string, mixed> $generation
     */
    #[Test]
    public function itSavesTheDryRunTextTheAdminSawWithoutAskingTheAiAgain(): void
    {
        $item = new JobItem(1, 1, 'product', '1', [TextGenerationStep::DRY_RUN_TEXT => 'Seen in the dry run.'], ItemStatus::Running);

        $outcome = $this->step->process(self::ADMIN_USER_ID, $item, $this->change());

        self::assertSame(ItemStatus::Applied, $outcome->status);
        self::assertSame(0, $outcome->aiTokens);
        self::assertSame([], $this->writer->products());
        self::assertSame('Seen in the dry run.', $this->catalog->value(1, 'meta_description'));
    }

    #[Test]
    public function aDryRunTextStillWaitsForApprovalWhenEveryTextIsReviewed(): void
    {
        $item = new JobItem(1, 1, 'product', '1', [TextGenerationStep::DRY_RUN_TEXT => 'Seen in the dry run.'], ItemStatus::Running);

        $outcome = $this->step->process(self::ADMIN_USER_ID, $item, $this->change(['review' => true]));

        self::assertSame(ItemStatus::Proposed, $outcome->status);
        self::assertNull($this->catalog->value(1, 'meta_description'));
    }

    #[Test]
    public function aDryRunWritesAndChecksATextWithoutSavingIt(): void
    {
        $this->writer->answering('A sturdy bag for every day.');

        $text = $this->step->write(self::ADMIN_USER_ID, 1, $this->change());

        self::assertSame('A sturdy bag for every day.', $text->text);
        self::assertTrue($text->isUsable());
        self::assertNull($this->catalog->value(1, 'meta_description'));
    }

    private function change(array $generation = []): ProductChange
    {
        return ProductChange::fromParams(['generate_text' => $generation + [
            'attribute' => 'meta_description',
            'instructions' => 'Short and friendly, mention the material.',
        ]]);
    }

    private function item(int $productId): JobItem
    {
        return new JobItem($productId, 1, 'product', (string)$productId, [], ItemStatus::Running);
    }
}
