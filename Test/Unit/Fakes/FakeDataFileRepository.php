<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\DataFile\DataFile;
use MagoAssistant\Mago\Service\DataFile\DataFileRepositoryInterface;

final class FakeDataFileRepository implements DataFileRepositoryInterface
{
    /** @var array<int, DataFile> */
    private array $files = [];

    public function save(int $adminUserId, string $fileName, array $columns, array $rows): DataFile
    {
        $file = new DataFile(count($this->files) + 1, $adminUserId, $fileName, $columns, $rows);
        $this->files[$file->id] = $file;

        return $file;
    }

    public function getForAdmin(int $fileId, int $adminUserId): ?DataFile
    {
        $file = $this->files[$fileId] ?? null;

        return $file?->adminUserId === $adminUserId ? $file : null;
    }

    public function deleteOlderThan(\DateTimeImmutable $cutoff): int
    {
        return 0;
    }
}
