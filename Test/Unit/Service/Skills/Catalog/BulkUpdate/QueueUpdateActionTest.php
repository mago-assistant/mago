<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Catalog\BulkUpdate;

use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Model\Config\JobsConfig;
use MagoAssistant\Mago\Service\Job\JobHandlerPool;
use MagoAssistant\Mago\Service\Job\JobPermission;
use MagoAssistant\Mago\Service\Job\JobScheduler;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\AttributeValues;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\PreviewSample;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\PreviewUpdateAction;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductUpdateJobHandler;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\QueueUpdateAction;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\UpdatePlanner;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\UpdatePreparer;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAdminsAuthorizationFactory;
use MagoAssistant\Mago\Service\Privacy\ConversationVault;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ChangeDescriber;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ChangeLabels;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ChangedSince;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\FileValueReader;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\UpdateSummary;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeCategoryNames;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeStoreManager;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeBackendUrl;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\TextGenerationStep;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\TextJobPlanner;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeProductFacts;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeTextWriter;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAttributeCatalog;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeDataFileRepository;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeEncryptor;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobStore;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeProductCatalog;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeProductSelector;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeScopeConfig;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobStarter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\StoreValueClearer;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeStoreValues;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAuthorization;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeDryRunTexts;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\TextDryRun;
use MagoAssistant\Mago\Service\Automation\ScheduledRunContext;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\StartTime;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeStoreTimezone;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeClock;

/**
 * The approval of a bulk update is bound to the preview the admin saw: the same products and the
 * same change, within the limit.
 */
final class QueueUpdateActionTest extends TestCase
{
    private const ADMIN_USER_ID = 7;
    private const PARAMS = ['skus' => ['BAG-1', 'BAG-2'], 'set_values' => ['status' => 'Disabled']];

    private FakeProductSelector $selector;
    private FakeJobStore $store;
    private FakeDataFileRepository $dataFiles;
    private ConversationVault $vault;
    private PreviewUpdateAction $preview;
    private FakeStoreValues $storeValues;
    private FakeDryRunTexts $dryRunTexts;
    private ScheduledRunContext $scheduledRun;
    private QueueUpdateAction $queue;

    protected function setUp(): void
    {
        $catalog = (new FakeProductCatalog())
            ->withProduct(1, 'BAG-1', ['status' => '1'])
            ->withProduct(2, 'BAG-2', ['status' => '1'])
            ->withProduct(3, 'BAG-3', ['status' => '1', 'meta_description' => 'Our best bag.']);
        $attributeValues = new AttributeValues(new FakeAttributeCatalog());
        $planner = new UpdatePlanner($catalog);
        $config = new JobsConfig(new FakeScopeConfig([
            'mago/general/enabled' => '1',
            JobsConfig::XML_PATH_ENABLED => '1',
            JobsConfig::XML_PATH_MAX_ITEMS => '2',
            JobsConfig::XML_PATH_MAX_ITEMS_WITHOUT_AI => '2',
        ]));
        $this->vault = new ConversationVault();
        $this->selector = new FakeProductSelector([1, 2], ['BAG-1' => 1, 'BAG-2' => 2, 'BAG-3' => 3]);
        $this->store = new FakeJobStore();
        $this->dataFiles = new FakeDataFileRepository();
        $preparer = new UpdatePreparer(
            $attributeValues,
            $this->selector,
            $config,
            new FakeEncryptor(),
            new Json(),
            new FileValueReader($this->dataFiles, $attributeValues),
            $catalog,
            new FakeAuthorization()
        );
        $this->storeValues = new FakeStoreValues();
        $textStep = new TextGenerationStep($attributeValues, $catalog, $planner, new FakeProductFacts(), new FakeTextWriter(), new StoreValueClearer(new FakeStoreValues(), $catalog, new ChangeLabels(new FakeAttributeCatalog(), new FakeCategoryNames(), new FakeStoreManager())));
        $textJobPlanner = new TextJobPlanner($textStep, $config);
        $labels = new ChangeLabels(new FakeAttributeCatalog(), new FakeCategoryNames([4 => 'Bags', 42 => 'Mago Test Bestsellers']), new FakeStoreManager());
        $describer = new ChangeDescriber($labels);
        $this->dryRunTexts = new FakeDryRunTexts();
        $this->scheduledRun = new ScheduledRunContext();
        $sample = new PreviewSample($planner, $catalog, $textStep, $labels, $this->storeValues, $this->dryRunTexts);

        $this->preview = new PreviewUpdateAction($preparer, $sample, $textJobPlanner, $describer, $this->storeValues, new TextDryRun($textStep, $this->dryRunTexts, $this->scheduledRun));
        $this->queue = new QueueUpdateAction(
            $preparer,
            $sample,
            new JobScheduler(
                $config,
                new JobHandlerPool([ProductUpdateJobHandler::TYPE => new ProductUpdateJobHandler($attributeValues, $planner, $catalog, $textStep, new StoreValueClearer(new FakeStoreValues(), $catalog, new ChangeLabels(new FakeAttributeCatalog(), new FakeCategoryNames(), new FakeStoreManager())), new ChangedSince($catalog, new FakeStoreValues()))]),
                new JobPermission(new FakeAdminsAuthorizationFactory([
                    self::ADMIN_USER_ID => [ProductUpdateJobHandler::ACL_PRODUCTS, ProductUpdateJobHandler::ACL_UPDATE_ATTRIBUTES],
                ])),
                $this->store,
            new FakeJobStarter()
            ),
            $catalog,
            $textJobPlanner,
            new PrivacyService(new PrivacyFilter($this->vault, new PiiHeuristic()), $this->vault, new PiiHeuristic()),
            new UpdateSummary($describer, $textJobPlanner),
            new SecureAdminUrl(new FakeBackendUrl()),
            $this->dryRunTexts,
            new StartTime(new FakeStoreTimezone(), new FakeClock('2026-12-15 12:00:00'))
        );
    }

    #[Test]
    public function itQueuesTheProductsOfThePreviewAsABackgroundJob(): void
    {
        $this->vault->beginConversation(42);
        $params = self::PARAMS + ['plan_id' => $this->planId(), 'title' => 'Disable bags'];

        $result = $this->queue->execute($params, self::ADMIN_USER_ID);

        self::assertTrue($result['success']);
        self::assertSame(2, $result['product_count']);
        $job = $this->store->getById($result['job_id']);
        self::assertSame('Disable bags', $job?->title);
        self::assertSame(self::ADMIN_USER_ID, $job->adminUserId);
        self::assertSame(42, $job->conversationId);
        self::assertSame('https://shop.test/admin/mago/jobs/view/id/' . $job->id . '/', $result['job_url'] ?? '');
        self::assertSame(['set_values' => ['status' => '2'], 'store_id' => 0], $job->definition['change']);
        self::assertSame(['pending' => 2], $this->store->countByStatus($job->id));
        self::assertSame('BAG-1', $this->store->itemLabel(1));
    }

    #[Test]
    public function itRefusesWhenTheSelectionChangedSinceThePreview(): void
    {
        $params = self::PARAMS + ['plan_id' => $this->planId()];
        $this->selector->givenMatches([1]);

        $refusal = $this->queue->findRefusal($params);

        self::assertNotNull($refusal);
        self::assertStringContainsString('differ from the preview (1 products match now)', $refusal['error']);
        self::assertArrayHasKey('error', $this->queue->execute($params, self::ADMIN_USER_ID));
        self::assertNull($this->store->nextRunnable());
    }

    #[Test]
    public function itRefusesWhenTheChangeDiffersFromThePreview(): void
    {
        $params = ['set_values' => ['status' => 'Enabled'], 'plan_id' => $this->planId()] + self::PARAMS;

        self::assertNotNull($this->queue->findRefusal($params));
    }

    #[Test]
    public function anAdminWhoMayNotSeeSalesCannotSelectProductsBySales(): void
    {
        $catalog = (new FakeProductCatalog())->withProduct(1, 'BAG-1', ['status' => '1']);
        $attributeValues = new AttributeValues(new FakeAttributeCatalog());
        $preparer = new UpdatePreparer(
            $attributeValues,
            $this->selector,
            new JobsConfig(new FakeScopeConfig(['mago/general/enabled' => '1', JobsConfig::XML_PATH_ENABLED => '1'])),
            new FakeEncryptor(),
            new Json(),
            new FileValueReader($this->dataFiles, $attributeValues),
            $catalog,
            new FakeAuthorization([UpdatePreparer::ACL_SALES])
        );

        $this->expectExceptionMessage('needs permission to see sales');

        $preparer->prepare(['top_sellers' => ['limit' => 3, 'days' => 30], 'set_values' => ['status' => 'Disabled']], self::ADMIN_USER_ID);
    }

    #[Test]
    public function withBackgroundJobsOffThereIsNoPreviewAndNoCard(): void
    {
        $catalog = (new FakeProductCatalog())->withProduct(1, 'BAG-1', ['status' => '1']);
        $attributeValues = new AttributeValues(new FakeAttributeCatalog());
        $preparer = new UpdatePreparer(
            $attributeValues,
            $this->selector,
            new JobsConfig(new FakeScopeConfig(['mago/general/enabled' => '1', JobsConfig::XML_PATH_ENABLED => '0'])),
            new FakeEncryptor(),
            new Json(),
            new FileValueReader($this->dataFiles, $attributeValues),
            $catalog,
            new FakeAuthorization()
        );
        $labels = new ChangeLabels(new FakeAttributeCatalog(), new FakeCategoryNames([4 => 'Bags', 42 => 'Mago Test Bestsellers']), new FakeStoreManager());
        $planner = new UpdatePlanner($catalog);
        $textStep = new TextGenerationStep($attributeValues, $catalog, $planner, new FakeProductFacts(), new FakeTextWriter(), new StoreValueClearer(new FakeStoreValues(), $catalog, $labels));
        $jobsOff = new JobsConfig(new FakeScopeConfig(['mago/general/enabled' => '1', JobsConfig::XML_PATH_ENABLED => '0']));
        $preview = new PreviewUpdateAction($preparer, new PreviewSample($planner, $catalog, $textStep, $labels, $this->storeValues, new FakeDryRunTexts()), new TextJobPlanner($textStep, $jobsOff), new ChangeDescriber($labels), $this->storeValues, new TextDryRun($textStep, new FakeDryRunTexts(), $this->scheduledRun));

        $result = $preview->execute(self::PARAMS, self::ADMIN_USER_ID);

        self::assertSame(UpdatePreparer::JOBS_OFF, $result['error'] ?? null);
        self::assertArrayNotHasKey('plan_id', $result);
    }

    #[Test]
    public function itTellsTheAiWhatTheAdminApprovedSoItDoesNotPreviewAgain(): void
    {
        $result = $this->queue->execute(self::PARAMS + ['plan_id' => $this->planId()], self::ADMIN_USER_ID);

        self::assertContains('Changes 2 products in the background: Status = Disabled', $result['approved_by_admin'] ?? []);
        self::assertStringContainsString('do not run preview_update again', $result['note'] ?? '');
        self::assertStringContainsString('Undo These Changes', $result['undo'] ?? '');
        self::assertSame('Bulk update: Status = Disabled', $this->store->getById($result['job_id'])?->title);
    }

    #[Test]
    public function itRefusesASelectionOverTheLimitInThePreviewAndAtQueueing(): void
    {
        $this->selector->givenMatches([1, 2, 3]);

        $preview = $this->preview->execute(self::PARAMS, self::ADMIN_USER_ID);

        self::assertStringContainsString('3 products match, more than the limit of 2', $preview['error']);
        self::assertArrayNotHasKey('plan_id', $preview);
        self::assertStringContainsString('more than the limit', $this->queue->findRefusal(self::PARAMS + ['plan_id' => 'x'])['error'] ?? '');
    }

    #[Test]
    public function itShowsTheCountTheScopeAndTheSampleOnTheCard(): void
    {
        $cautions = $this->queue->getCautions(self::PARAMS + ['plan_id' => $this->planId()], self::ADMIN_USER_ID);

        self::assertSame('Changes 2 products in the background: Status = Disabled', $cautions[0]);
        self::assertSame('Applies to: all store views, except those with their own value', $cautions[1]);
        self::assertContains('Example BAG-1: Status Enabled → Disabled', $cautions);
        self::assertContains('Example BAG-2: Status Enabled → Disabled', $cautions);
    }

    #[Test]
    public function thePreviewNamesStoreViewsWhereProductsKeepTheirOwnValue(): void
    {
        $this->storeValues->withStoreValue(1, 'status', 'Dutch (nl)', 4, '2')->withStoreValue(2, 'status', 'Dutch (nl)');

        $preview = $this->preview->execute(self::PARAMS, self::ADMIN_USER_ID);
        $clearing = $this->preview->execute(self::PARAMS + ['clear_store_values' => true], self::ADMIN_USER_ID);

        self::assertSame([['store_view' => 'Dutch (nl)', 'attribute' => 'status', 'products' => 2]], $preview['store_view_values']);
        self::assertSame(['store_view' => 'Dutch (nl)', 'sku' => 'BAG-1', 'field' => 'Status', 'value' => 'Disabled'], $preview['store_view_values_of_sample'][0] ?? null);
        self::assertStringContainsString('clear_store_values: true', $preview['store_view_values_note']);
        self::assertStringContainsString('are removed', $clearing['store_view_values_note']);
        self::assertContains('Example BAG-1: Status Enabled → Disabled; Status (Dutch (nl)) Disabled → (uses the default)', $this->queue->getCautions(
            self::PARAMS + ['clear_store_values' => true, 'plan_id' => $clearing['plan_id']],
            self::ADMIN_USER_ID
        ));
        self::assertStringContainsString('Store views that had their own value lose it', implode(' ', $this->queue->getCautions(
            self::PARAMS + ['clear_store_values' => true, 'plan_id' => $clearing['plan_id']],
            self::ADMIN_USER_ID
        )));
    }

    #[Test]
    public function aCategoryChangeInTheSampleNamesTheCategoryAndSaysOnlyWhatChanges(): void
    {
        $preview = $this->preview->execute(['skus' => ['BAG-1'], 'categories' => ['mode' => 'add', 'category_ids' => [42]]], self::ADMIN_USER_ID);

        $change = $preview['sample'][0]['changes'][0] ?? [];
        self::assertSame('added to Mago Test Bestsellers', $change['change'] ?? null);
        self::assertStringNotContainsString('42', (string)($change['new'] ?? ''));
        $cautions = $this->queue->getCautions(['skus' => ['BAG-1'], 'categories' => ['mode' => 'add', 'category_ids' => [42]], 'plan_id' => $preview['plan_id']], self::ADMIN_USER_ID);
        self::assertContains('Example BAG-1: Categories: added to Mago Test Bestsellers', $cautions);
        self::assertContains('Applies to: all store views (categories are the same in every store view)', $cautions);
    }

    #[Test]
    public function itPreviewsWithoutChangingAnything(): void
    {
        $preview = $this->preview->execute(self::PARAMS, self::ADMIN_USER_ID);

        self::assertSame(2, $preview['product_count']);
        self::assertSame('Status = Disabled', $preview['change']);
        self::assertSame([['field' => 'Status', 'old' => 'Enabled', 'new' => 'Disabled']], $preview['sample'][0]['changes']);
        self::assertNull($this->store->nextRunnable());
    }

    #[Test]
    public function itGivesEachProductItsOwnValueFromTheAdminsDataFile(): void
    {
        $file = $this->dataFiles->save(self::ADMIN_USER_ID, 'supplier.csv', ['Artikel', 'Inkoop'], [
            ['Artikel' => 'BAG-1', 'Inkoop' => '12,50'],
            ['Artikel' => 'bag-2', 'Inkoop' => '9.95'],
            ['Artikel' => 'NOT-IN-SHOP', 'Inkoop' => '1'],
            ['Artikel' => 'BAG-3', 'Inkoop' => ''],
        ]);
        $params = ['values_from_file' => ['file_id' => $file->id, 'sku_column' => 'Artikel', 'value_column' => 'Inkoop', 'attribute' => 'cost']];

        $preview = $this->preview->execute($params, self::ADMIN_USER_ID);
        $result = $this->queue->execute($params + ['plan_id' => $preview['plan_id'] ?? ''], self::ADMIN_USER_ID);

        self::assertSame(2, $preview['product_count']);
        self::assertSame(['NOT-IN-SHOP'], $preview['file_skus_not_in_catalog']);
        self::assertSame(1, $preview['file_rows_without_value']);
        self::assertSame([['field' => 'Cost', 'old' => null, 'new' => '12.50']], $preview['sample'][0]['changes']);
        self::assertTrue($result['success'] ?? false, json_encode($result) ?: '');
        self::assertSame(['pending' => 2], $this->store->countByStatus($result['job_id']));
    }

    #[Test]
    public function theCardSaysHowManyRowsOfTheFileHaveNoValue(): void
    {
        $file = $this->dataFiles->save(self::ADMIN_USER_ID, 'supplier.csv', ['Artikel', 'Inkoop'], [
            ['Artikel' => 'BAG-1', 'Inkoop' => '12,50'],
            ['Artikel' => 'BAG-2', 'Inkoop' => ''],
        ]);
        $params = ['values_from_file' => ['file_id' => $file->id, 'sku_column' => 'Artikel', 'value_column' => 'Inkoop', 'attribute' => 'cost']];
        $preview = $this->preview->execute($params, self::ADMIN_USER_ID);

        $cautions = $this->queue->getCautions($params + ['plan_id' => $preview['plan_id'] ?? ''], self::ADMIN_USER_ID);

        self::assertContains('1 row in the file has no value and is skipped.', $cautions);
    }

    #[Test]
    public function everyFieldOfThePreviewReachesTheAiThroughThePrivacyFilter(): void
    {
        $this->storeValues->withStoreValue(1, 'status', 'Dutch (nl)');
        $file = $this->dataFiles->save(self::ADMIN_USER_ID, 'supplier.csv', ['Artikel', 'Inkoop'], [
            ['Artikel' => 'BAG-1', 'Inkoop' => '12,50'],
            ['Artikel' => 'NOT-IN-SHOP', 'Inkoop' => '1'],
            ['Artikel' => 'BAG-2', 'Inkoop' => ''],
        ]);

        $previews = [
            $this->preview->execute(self::PARAMS, self::ADMIN_USER_ID),
            $this->preview->execute(['values_from_file' => ['file_id' => $file->id, 'sku_column' => 'Artikel', 'value_column' => 'Inkoop', 'attribute' => 'cost']], self::ADMIN_USER_ID),
        ];

        $unclassified = array_diff(
            array_unique(array_merge(...array_map($this->keysOf(...), $previews))),
            array_keys($this->preview->getFieldClassification())
        );
        self::assertSame([], array_values($unclassified), 'The privacy filter drops fields that are not classified');
    }

    /**
     * @param array<mixed> $data
     * @return list<string>
     */
    private function keysOf(array $data): array
    {
        $keys = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $keys[] = $key;
            }
            if (is_array($value)) {
                $keys = array_merge($keys, $this->keysOf($value));
            }
        }

        return $keys;
    }

    #[Test]
    public function itRefusesAnotherAdminsDataFile(): void
    {
        $file = $this->dataFiles->save(99, 'supplier.csv', ['sku', 'cost'], [['sku' => 'BAG-1', 'cost' => '1']]);

        $preview = $this->preview->execute(
            ['values_from_file' => ['file_id' => $file->id, 'sku_column' => 'sku', 'value_column' => 'cost', 'attribute' => 'cost']],
            self::ADMIN_USER_ID
        );

        self::assertStringContainsString('was attached by someone else', $preview['error']);
    }

    #[Test]
    public function itRefusesAFileWithValuesThatDoNotFitTheAttribute(): void
    {
        $file = $this->dataFiles->save(self::ADMIN_USER_ID, 'supplier.csv', ['sku', 'name'], [['sku' => 'BAG-1', 'name' => 'Leather bag']]);

        $preview = $this->preview->execute(
            ['values_from_file' => ['file_id' => $file->id, 'sku_column' => 'sku', 'value_column' => 'name', 'attribute' => 'cost']],
            self::ADMIN_USER_ID
        );

        self::assertStringContainsString('1 rows have a value that cannot be used for cost', $preview['error']);
    }

    #[Test]
    public function itQueuesWrittenTextsWithABudgetAndAFailureLimit(): void
    {
        $params = ['skus' => ['BAG-1', 'BAG-2'], 'generate_text' => ['attribute' => 'meta_description', 'instructions' => 'Short and friendly.']];

        $preview = $this->preview->execute($params, self::ADMIN_USER_ID);
        $result = $this->queue->execute($params + ['plan_id' => $preview['plan_id'] ?? ''], self::ADMIN_USER_ID);

        self::assertSame('Each text is saved as soon as it is written. The products from the dry run get exactly the texts it wrote.', $preview['ai_writing'][0]);
        self::assertSame('Estimated AI cost at Claude Sonnet prices: about $0.01. Safety limit: the job pauses at 300,000 tokens, about $1.16 at those prices.', $preview['ai_writing'][1]);
        self::assertSame('The AI writes 2 texts: at most 160 characters, no HTML, in English (United States).', $preview['ai_writing'][2]);
        self::assertSame('A sturdy bag for every day.', $preview['sample'][0]['changes'][0]['new']);
        self::assertSame('A sturdy bag for every day.', $this->store->itemPayload(1)[TextGenerationStep::DRY_RUN_TEXT] ?? null);
        $job = $this->store->getById($result['job_id'] ?? 0);
        self::assertSame(300000, $job?->aiTokenBudget);
        self::assertSame(0.1, $job->definition['max_failure_ratio']);
        self::assertNull($job->pauseAfterItems);
        self::assertStringContainsString('Meta Description written by AI where it is empty', $job->definition['summary'][0]);
    }

    #[Test]
    public function theCardOfATextJobSaysTheAiWritesAndShowsTheDryRunTexts(): void
    {
        $params = ['skus' => ['BAG-1', 'BAG-2'], 'generate_text' => ['attribute' => 'meta_description', 'instructions' => 'Short and friendly.']];
        $preview = $this->preview->execute($params, self::ADMIN_USER_ID);

        $cautions = $this->queue->getCautions($params + ['plan_id' => $preview['plan_id'] ?? ''], self::ADMIN_USER_ID);

        self::assertStringStartsWith('The AI writes texts for 2 products in the background:', $cautions[0]);
        self::assertContains('Example BAG-1: Meta Description (empty) → A sturdy bag for every day.', $cautions);
    }

    #[Test]
    public function aTextJobCannotBeQueuedWithoutItsDryRun(): void
    {
        $params = ['skus' => ['BAG-1', 'BAG-2'], 'generate_text' => ['attribute' => 'meta_description', 'instructions' => 'Short and friendly.']];
        $planId = $this->preview->execute($params, self::ADMIN_USER_ID)['plan_id'] ?? '';
        $this->dryRunTexts->forget($planId);

        $result = $this->queue->execute($params + ['plan_id' => $planId], self::ADMIN_USER_ID);

        self::assertStringContainsString('No dry run is kept for this plan', $result['error'] ?? '');
    }

    #[Test]
    public function aTextJobForProductsThatAllKeepTheirTextSaysSoInsteadOfAskingForADryRun(): void
    {
        $params = ['skus' => ['BAG-3'], 'generate_text' => ['attribute' => 'meta_description', 'instructions' => 'Short and friendly.']];
        $planId = $this->preview->execute($params, self::ADMIN_USER_ID)['plan_id'] ?? '';

        $result = $this->queue->execute($params + ['plan_id' => $planId], self::ADMIN_USER_ID);

        self::assertSame('Every selected product already has text. Ask to replace existing text to rewrite it.', $result['error'] ?? null);
    }

    #[Test]
    public function aScheduledQuestionGetsNoDryRunBecauseNobodyReadsIt(): void
    {
        $params = ['skus' => ['BAG-1', 'BAG-2'], 'generate_text' => ['attribute' => 'meta_description', 'instructions' => 'Short and friendly.']];

        $preview = $this->scheduledRun->during(fn (): array => $this->preview->execute($params, self::ADMIN_USER_ID));

        self::assertNull($preview['dry_run'] ?? null);
        self::assertSame([], $this->dryRunTexts->plans());
    }

    #[Test]
    public function previewingTheSameTextJobTwiceAsksTheAiOnce(): void
    {
        $params = ['skus' => ['BAG-1', 'BAG-2'], 'generate_text' => ['attribute' => 'meta_description', 'instructions' => 'Short and friendly.']];

        $first = $this->preview->execute($params, self::ADMIN_USER_ID);
        $second = $this->preview->execute($params, self::ADMIN_USER_ID);

        self::assertSame($first['sample'], $second['sample']);
        self::assertSame([$first['plan_id']], $this->dryRunTexts->plans());
    }

    #[Test]
    public function aJobForLaterStartsAtTheStoresTimeAndSaysSoOnTheCard(): void
    {
        $params = self::PARAMS + ['plan_id' => $this->planId(), StartTime::PARAM => '2026-12-21 07:00'];

        $cautions = $this->queue->getCautions($params, self::ADMIN_USER_ID);
        $result = $this->queue->execute($params, self::ADMIN_USER_ID);

        $job = $this->store->getById($result['job_id'] ?? 0);
        self::assertSame(JobStatus::Scheduled, $job?->status);
        self::assertSame('2026-12-21 06:00:00', $job->startsAt?->format('Y-m-d H:i:s'), 'Amsterdam is UTC+1 in December');
        self::assertStringStartsWith('Starts on Dec 21, 2026, 7:00:00', $cautions[1]);
        self::assertStringContainsString('Starts on', $result['message'] ?? '');
    }

    #[Test]
    public function aStartTimeTooSoonOrTooFarAheadIsRefusedBeforeTheCard(): void
    {
        $tooSoon = $this->queue->findRefusal(self::PARAMS + ['plan_id' => $this->planId(), StartTime::PARAM => '2026-12-15 13:02']);
        $tooFar = $this->queue->findRefusal(self::PARAMS + ['plan_id' => $this->planId(), StartTime::PARAM => '2027-02-01 07:00']);
        $garbled = $this->queue->findRefusal(self::PARAMS + ['plan_id' => $this->planId(), StartTime::PARAM => 'next monday']);

        self::assertStringContainsString('at least 5 minutes from now', $tooSoon['error'] ?? '');
        self::assertStringContainsString('at most 30 days ahead', $tooFar['error'] ?? '');
        self::assertStringContainsString('like 2026-12-21 07:00', $garbled['error'] ?? '');
    }

    private function planId(): string
    {
        return (string)$this->preview->execute(self::PARAMS, self::ADMIN_USER_ID)['plan_id'];
    }
}
