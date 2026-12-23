<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Catalog\ProductManagement;

use Magento\Catalog\Model\Product\Media\Config;
use Magento\Catalog\Model\ResourceModel\Product\Gallery;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement\ProductCopyImages;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ProductCopyImagesTest extends TestCase
{
    #[Test]
    public function rollbackOnlyDeletesUnusedFilesInTheCatalogMediaDirectory(): void
    {
        $media = $this->createMock(WriteInterface::class);
        $media->expects(self::once())->method('isFile')->with('catalog/product/copy.jpg')->willReturn(true);
        $media->expects(self::once())->method('delete')->with('catalog/product/copy.jpg');
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->expects(self::once())->method('getDirectoryWrite')->with(DirectoryList::MEDIA)->willReturn($media);
        $gallery = $this->createStub(Gallery::class);
        $gallery->method('countImageUses')->willReturnMap([['/in-use.jpg', 1], ['/copy.jpg', 0]]);
        $config = $this->createMock(Config::class);
        $config->expects(self::once())->method('getMediaPath')->with('/copy.jpg')->willReturn('catalog/product/copy.jpg');

        $images = new ProductCopyImages($filesystem, $config, $gallery, new NullLogger());
        $images->removeUnused(['/in-use.jpg', '../outside.jpg', '', '/copy.jpg']);
    }
}
