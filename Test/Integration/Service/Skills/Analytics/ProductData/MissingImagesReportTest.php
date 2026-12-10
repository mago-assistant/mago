<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Service\Skills\Analytics\ProductData;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Media\Config as MediaConfig;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\Store;
use Magento\TestFramework\Helper\Bootstrap;
use MagoAssistant\Mago\Service\Skills\Analytics\ProductData\MissingImagesReport;
use MagoAssistant\Mago\Service\Store\ThemeImageRoles;
use PHPUnit\Framework\TestCase;

/**
 * Issue #383 against the rows Magento itself writes when a product is saved: the report has to
 * find per store view what product_debug media_gallery flags for one SKU.
 *
 * Needs a second store view, like MediaGalleryActionStoreScopeTest: with a single one Magento
 * saves the image roles on the default scope, whichever store view the product is saved in.
 * Creating a store view does not survive a transaction rollback, so isolation is off and the
 * fixtures remove what they made.
 *
 * @magentoDataFixture Magento/Catalog/_files/multiple_products.php
 * @magentoDataFixture Magento/Store/_files/second_store.php
 * @magentoDbIsolation disabled
 */
final class MissingImagesReportTest extends TestCase
{
    private const SHOWN_SKU = 'simple1';
    private const SHOWN = 10;
    private const OTHER_SHOWN = 11;
    private const DISABLED = 12;
    private const TEST_MEDIA_DIR = '/m/mgtest3/';

    private ProductRepositoryInterface $productRepository;
    private MediaConfig $mediaConfig;
    private WriteInterface $mediaDirectory;
    private StoreInterface $defaultStore;
    private StoreInterface $secondStore;

    protected function setUp(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $this->productRepository = $objectManager->create(ProductRepositoryInterface::class);
        $this->mediaConfig = $objectManager->get(MediaConfig::class);
        $this->mediaDirectory = $objectManager->get(Filesystem::class)->getDirectoryWrite(DirectoryList::MEDIA);

        $storeRepository = $objectManager->get(StoreRepositoryInterface::class);
        $this->defaultStore = $storeRepository->get('default');
        $this->secondStore = $storeRepository->get('fixture_second_store');
    }

    protected function tearDown(): void
    {
        $this->mediaDirectory->delete($this->mediaConfig->getBaseMediaPath() . self::TEST_MEDIA_DIR);
        $this->mediaDirectory->delete($this->mediaConfig->getBaseTmpMediaPath() . self::TEST_MEDIA_DIR);
    }

    public function testAProductWithoutGalleryImagesCountsInEveryStoreView(): void
    {
        foreach ([$this->defaultStore, $this->secondStore] as $store) {
            $live = $this->reasons($store, true);
            self::assertSame(MissingImagesReport::REASON_NO_GALLERY, $live[self::SHOWN] ?? null);
            self::assertSame(MissingImagesReport::REASON_NO_GALLERY, $live[self::OTHER_SHOWN] ?? null);
            self::assertArrayNotHasKey(self::DISABLED, $live, 'a disabled product is not live');

            $every = $this->reasons($store, false);
            self::assertSame(MissingImagesReport::REASON_NO_GALLERY, $every[self::DISABLED] ?? null);
        }
    }

    public function testAProductWithAShownImageAndABaseImageDoesNotCount(): void
    {
        $this->giveImage(self::SHOWN_SKU);

        self::assertArrayNotHasKey(self::SHOWN, $this->reasons($this->defaultStore, true));
        self::assertArrayNotHasKey(self::SHOWN, $this->reasons($this->secondStore, true));
    }

    public function testAnImageHiddenInOneStoreViewCountsThereOnly(): void
    {
        $this->giveImage(self::SHOWN_SKU);
        $secondStoreId = (int)$this->secondStore->getId();
        $product = $this->productRepository->get(self::SHOWN_SKU, false, $secondStoreId, true);
        $entries = $product->getMediaGalleryEntries();
        $entries[0]->setDisabled(true);
        $product->setMediaGalleryEntries($entries);
        $product->setStoreId($secondStoreId);
        $this->productRepository->save($product);

        self::assertArrayNotHasKey(self::SHOWN, $this->reasons($this->defaultStore, true));
        self::assertSame(
            MissingImagesReport::REASON_ALL_DISABLED,
            $this->reasons($this->secondStore, true)[self::SHOWN] ?? null
        );
    }

    public function testAnImageHiddenOnTheDefaultScopeCountsInEveryStoreView(): void
    {
        $this->giveImage(self::SHOWN_SKU, hidden: true);

        foreach ([$this->defaultStore, $this->secondStore] as $store) {
            self::assertSame(
                MissingImagesReport::REASON_ALL_DISABLED,
                $this->reasons($store, true)[self::SHOWN] ?? null
            );
        }
    }

    public function testABaseImageUnsetInOneStoreViewCountsThereOnly(): void
    {
        $this->giveImage(self::SHOWN_SKU);
        $secondStoreId = (int)$this->secondStore->getId();
        $product = $this->productRepository->get(self::SHOWN_SKU, false, $secondStoreId, true);
        $product->setStoreId($secondStoreId);
        $product->setImage('no_selection');
        $this->productRepository->save($product);

        self::assertArrayNotHasKey(self::SHOWN, $this->reasons($this->defaultStore, true));
        $result = $this->storeResult($this->secondStore, true);
        self::assertSame(MissingImagesReport::REASON_NO_ROLE_IMAGE, $result['reasons'][self::SHOWN] ?? null);
        self::assertSame(['image'], $result['missing_roles'][self::SHOWN] ?? null);
    }

    /**
     * #394: a role counts when the theme shows it. Luma shows small_image in its listings.
     */
    public function testASmallImageUnsetInOneStoreViewCountsThereWhenTheThemeShowsIt(): void
    {
        $this->giveImage(self::SHOWN_SKU);
        $secondStoreId = (int)$this->secondStore->getId();
        $product = $this->productRepository->get(self::SHOWN_SKU, false, $secondStoreId, true);
        $product->setStoreId($secondStoreId);
        $product->setSmallImage('no_selection');
        $this->productRepository->save($product);

        self::assertArrayNotHasKey(self::SHOWN, $this->reasons($this->defaultStore, true));
        $result = $this->storeResult($this->secondStore, true);
        self::assertSame(MissingImagesReport::REASON_NO_ROLE_IMAGE, $result['reasons'][self::SHOWN] ?? null);
        self::assertSame(['small_image'], $result['missing_roles'][self::SHOWN] ?? null);
        self::assertArrayNotHasKey(self::SHOWN, $this->reasons($this->secondStore, true, ['image', 'thumbnail']));
    }

    public function testTheCountAndTheDetailsMatchTheListedProducts(): void
    {
        $report = $this->report();
        $result = $report->forStore(
            (int)$this->defaultStore->getId(),
            (int)$this->defaultStore->getWebsiteId(),
            ThemeImageRoles::DEFAULT_ROLES,
            false,
            'simple',
            50
        );

        self::assertGreaterThanOrEqual(3, $result['count']);
        self::assertSame(
            ['sku' => 'simple3', 'name' => 'Simple Product3', 'type' => 'simple', 'status' => 'disabled',
                'visibility' => 'Catalog'],
            $report->details([self::DISABLED], (int)$this->defaultStore->getId())[self::DISABLED] ?? null
        );
    }

    /**
     * @param list<string> $roles
     * @return array<int,string> Product id => reason
     */
    private function reasons(
        StoreInterface $store,
        bool $onlyLive,
        array $roles = ThemeImageRoles::DEFAULT_ROLES
    ): array {
        return $this->storeResult($store, $onlyLive, $roles)['reasons'];
    }

    /**
     * @param list<string> $roles
     * @return array{count:int,reasons:array<int,string>,missing_roles:array<int,list<string>>}
     */
    private function storeResult(
        StoreInterface $store,
        bool $onlyLive,
        array $roles = ThemeImageRoles::DEFAULT_ROLES
    ): array {
        return $this->report()
            ->forStore((int)$store->getId(), (int)$store->getWebsiteId(), $roles, $onlyLive, null, 50);
    }

    /**
     * A new report for every question: it keeps the results of the store views it has scanned.
     */
    private function report(): MissingImagesReport
    {
        return Bootstrap::getObjectManager()->create(MissingImagesReport::class);
    }

    /**
     * One gallery image on the default scope, set as the base image. The tmp file has to exist:
     * Gallery\CreateHandler moves every new entry out of the tmp media directory on save.
     */
    private function giveImage(string $sku, bool $hidden = false): void
    {
        $relativePath = self::TEST_MEDIA_DIR . 'image.jpg';
        $this->mediaDirectory->writeFile($this->mediaConfig->getBaseTmpMediaPath() . $relativePath, 'test-image-bytes');

        $product = $this->productRepository->get($sku);
        $product->setStoreId(Store::DEFAULT_STORE_ID);
        $product->setData('media_gallery', ['images' => [
            [
                'file' => $relativePath,
                'position' => 1,
                'label' => 'Image',
                'disabled' => $hidden ? 1 : 0,
                'media_type' => 'image',
            ],
        ]]);
        $product->setImage($relativePath)->setSmallImage($relativePath)->setThumbnail($relativePath);
        $product->setCanSaveCustomOptions(true);
        // The model's own save takes gallery entries as plain file references; the repository
        // wants base64 content for a new entry.
        $product->save();
        $this->productRepository->cleanCache();
    }
}
