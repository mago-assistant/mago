<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement;

use Magento\Catalog\Model\Product\Media\Config;
use Magento\Catalog\Model\ResourceModel\Product\Gallery;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Psr\Log\LoggerInterface;

/**
 * Database rollback leaves the physical copies made by Magento's gallery handler behind.
 */
class ProductCopyImages
{
    public function __construct(
        private readonly Filesystem $filesystem,
        private readonly Config $config,
        private readonly Gallery $gallery,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param string[] $files Newly generated paths from the gallery's duplicate map
     */
    public function removeUnused(array $files): void
    {
        foreach ($files as $file) {
            try {
                if (!$file || str_contains($file, '..') || $this->gallery->countImageUses($file) > 0) {
                    continue;
                }
                $media = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
                $path = $this->config->getMediaPath($file);
                if ($media->isFile($path)) {
                    $media->delete($path);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Could not remove a rolled-back product image.', ['exception' => $e]);
            }
        }
    }
}
