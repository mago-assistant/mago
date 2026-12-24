<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Memory;

use MagoAssistant\Mago\Service\Memory\AdminMemory;
use MagoAssistant\Mago\Service\Skills\Memory\SavePreferenceAction;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAdminMemory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SavePreferenceActionTest extends TestCase
{
    private const ADMIN = 3;
    private const REQUEST = ['preference' => AdminMemory::LOW_STOCK_THRESHOLD, 'value' => 50];

    #[Test]
    public function theCardAsksToChangeTheCurrentValueForThisAdminOnly(): void
    {
        $memory = (new FakeAdminMemory())->withSaved(self::ADMIN, AdminMemory::LOW_STOCK_THRESHOLD, 20);

        $proposal = (new SavePreferenceAction($memory))->getProposal(self::REQUEST, self::ADMIN);

        self::assertSame(
            'Change your low-stock threshold from 20 to 50 units for future reports? This applies to you only.',
            $proposal['question']
        );
        self::assertSame(['Save for me', 'Just this time'], [$proposal['confirm'], $proposal['decline']]);
    }

    #[Test]
    public function withoutASavedValueTheCardStartsFromTheReportDefault(): void
    {
        $memory = new FakeAdminMemory();
        $memory->setEnabled(self::ADMIN, true);

        $proposal = (new SavePreferenceAction($memory))->getProposal(self::REQUEST, self::ADMIN);

        self::assertStringContainsString('from 5 to 50 units', $proposal['question']);
    }

    #[Test]
    public function noCardIsShownWhileMemoryIsOffOrForAValueMemoryCannotHold(): void
    {
        $memory = new FakeAdminMemory();
        $action = new SavePreferenceAction($memory);

        self::assertStringContainsString('switched off', $action->findRefusalFor(self::REQUEST, self::ADMIN)['error']);
        $memory->setEnabled(self::ADMIN, true);
        self::assertNull($action->findRefusalFor(self::REQUEST, self::ADMIN));
        self::assertArrayHasKey('error', $action->findRefusalFor(['value' => 0] + self::REQUEST, self::ADMIN));
        self::assertArrayHasKey(
            'error',
            $action->findRefusalFor(['preference' => 'system_prompt'] + self::REQUEST, self::ADMIN)
        );
    }

    #[Test]
    public function savingChecksAgainAndStoresTheValueForTheSignedInAdmin(): void
    {
        $memory = (new FakeAdminMemory())->withSaved(self::ADMIN, AdminMemory::LOW_STOCK_THRESHOLD, 20);
        $action = new SavePreferenceAction($memory);

        $result = $action->execute(self::REQUEST, self::ADMIN);

        self::assertSame([true, 50, 20], [$result['saved'], $result['value'], $result['previous_value']]);
        self::assertSame(50, $memory->recall(self::ADMIN, AdminMemory::LOW_STOCK_THRESHOLD));
        $memory->setEnabled(self::ADMIN, false);
        self::assertArrayHasKey('error', $action->execute(['value' => 60] + self::REQUEST, self::ADMIN));
        self::assertSame([AdminMemory::LOW_STOCK_THRESHOLD => 50], $memory->saved(self::ADMIN));
    }
}
