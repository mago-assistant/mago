<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Memory;

use MagoAssistant\Mago\Service\Memory\AdminMemory;
use MagoAssistant\Mago\Service\Skills\Memory\SavePreferenceAction;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAdminMemory;
use PHPUnit\Framework\Attributes\DataProvider;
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
    public function savingTheApprovedCardStoresTheValueForTheSignedInAdmin(): void
    {
        $memory = (new FakeAdminMemory())->withSaved(self::ADMIN, AdminMemory::LOW_STOCK_THRESHOLD, 20);
        $action = new SavePreferenceAction($memory);

        $result = $action->execute($this->approved($action, self::REQUEST), self::ADMIN);

        self::assertSame([true, 50, 20], [$result['saved'], $result['value'], $result['previous_value']]);
        self::assertSame(50, $memory->recall(self::ADMIN, AdminMemory::LOW_STOCK_THRESHOLD));
    }

    #[Test]
    public function withoutTheBindingOfTheCardTheAdminApprovedNothingIsSaved(): void
    {
        $memory = (new FakeAdminMemory())->withSaved(self::ADMIN, AdminMemory::LOW_STOCK_THRESHOLD, 20);
        $action = new SavePreferenceAction($memory);
        $approved = $this->approved($action, self::REQUEST);

        $attempts = [
            'no card' => self::REQUEST,
            'another admin accepts it' => $approved,
            'another value than the card showed' => ['value' => 70] + $approved,
        ];
        $results = [
            'no card' => $action->execute($attempts['no card'], self::ADMIN),
            'another admin accepts it' => $action->execute($attempts['another admin accepts it'], self::ADMIN + 1),
            'another value than the card showed' => $action->execute(
                $attempts['another value than the card showed'],
                self::ADMIN
            ),
        ];

        foreach ($results as $attempt => $result) {
            self::assertArrayHasKey('error', $result, $attempt);
        }
        self::assertSame([AdminMemory::LOW_STOCK_THRESHOLD => 20], $memory->saved(self::ADMIN));
        self::assertSame([], $memory->saved(self::ADMIN + 1));
    }

    /**
     * @return iterable<string, array{callable(FakeAdminMemory): void}>
     */
    public static function changesAfterTheCardWasShown(): iterable
    {
        yield 'edited in My Memory' => [static fn (FakeAdminMemory $memory) => $memory->save(
            self::ADMIN,
            AdminMemory::LOW_STOCK_THRESHOLD,
            30
        )];
        yield 'forgotten in another tab' => [static fn (FakeAdminMemory $memory) => $memory->forget(
            self::ADMIN,
            AdminMemory::LOW_STOCK_THRESHOLD
        )];
        yield 'all cleared' => [static fn (FakeAdminMemory $memory) => $memory->clear(self::ADMIN)];
        yield 'switched off and on again' => [static function (FakeAdminMemory $memory): void {
            $memory->setEnabled(self::ADMIN, false);
            $memory->setEnabled(self::ADMIN, true);
        }];
    }

    #[Test]
    #[DataProvider('changesAfterTheCardWasShown')]
    public function aCardShownBeforeTheMemoryChangedCannotSave(callable $change): void
    {
        $memory = (new FakeAdminMemory())->withSaved(self::ADMIN, AdminMemory::LOW_STOCK_THRESHOLD, 20);
        $action = new SavePreferenceAction($memory);
        $approved = $this->approved($action, self::REQUEST);
        $change($memory);
        $before = $memory->saved(self::ADMIN);

        $result = $action->execute($approved, self::ADMIN);

        self::assertStringContainsString('Ask again to see a new card', $result['error']);
        self::assertSame($before, $memory->saved(self::ADMIN), 'Not overwritten, and not recreated');
    }

    /**
     * The parameters as a confirmed card runs them: with the binding the card was shown with
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function approved(SavePreferenceAction $action, array $params): array
    {
        return $params + ['_proposal' => $action->getProposal($params, self::ADMIN)['binding']];
    }
}
