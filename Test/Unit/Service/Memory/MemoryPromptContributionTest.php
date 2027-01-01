<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Memory;

use MagoAssistant\Mago\Service\Memory\AdminMemory;
use MagoAssistant\Mago\Service\Memory\MemoryPromptContribution;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAdminMemory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MemoryPromptContributionTest extends TestCase
{
    private const ADMIN = 3;

    #[Test]
    public function theModelIsToldTheSavedValueSoItDoesNotSendTheDocumentedDefault(): void
    {
        $memory = (new FakeAdminMemory())->withSaved(self::ADMIN, AdminMemory::LOW_STOCK_THRESHOLD, 20);

        $prompt = (new MemoryPromptContribution($memory))->contribute(null, self::ADMIN);

        self::assertStringContainsString(
            '- Low-stock threshold: 20 units, the threshold of product_data low_stock',
            $prompt
        );
        self::assertStringContainsString('for this answer only; it is not saved', $prompt);
    }

    #[Test]
    public function nothingIsSaidWhileMemoryIsOffOrEmpty(): void
    {
        $memory = (new FakeAdminMemory())->withSaved(self::ADMIN, AdminMemory::LOW_STOCK_THRESHOLD, 20, false);
        $contribution = new MemoryPromptContribution($memory);

        self::assertSame('', $contribution->contribute(null, self::ADMIN));
        $memory->setEnabled(self::ADMIN, true);
        $memory->clear(self::ADMIN);
        self::assertSame('', $contribution->contribute(null, self::ADMIN));
    }
}
