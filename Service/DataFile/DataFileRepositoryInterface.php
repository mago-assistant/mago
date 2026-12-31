<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\DataFile;

interface DataFileRepositoryInterface
{
    /**
     * @param list<string> $columns
     * @param list<array<string, string>> $rows
     */
    public function save(int $adminUserId, string $fileName, array $columns, array $rows): DataFile;

    /**
     * The file, only when it belongs to this admin
     */
    public function getForAdmin(int $fileId, int $adminUserId): ?DataFile;

    public function deleteOlderThan(\DateTimeImmutable $cutoff): int;
}
