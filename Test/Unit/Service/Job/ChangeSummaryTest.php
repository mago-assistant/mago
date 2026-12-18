<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Job;

use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Model\Job\JobItemRepository;
use MagoAssistant\Mago\Service\Job\ChangeSummary;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ChangeLabels;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAttributeCatalog;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeCategoryNames;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeStoreManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ChangeSummaryTest extends TestCase
{
    private ChangeSummary $summary;

    protected function setUp(): void
    {
        $storeManager = new FakeStoreManager();
        $this->summary = new ChangeSummary(
            new Json(),
            new ChangeLabels(new FakeAttributeCatalog(), new FakeCategoryNames(), $storeManager),
            $storeManager
        );
    }

    #[Test]
    public function aRetriedProposalShowsTheNewTextNotTheFailedAttemptInTheChangeLog(): void
    {
        $item = $this->item(ItemStatus::Proposed, 'Our bag.', 'The new text.', 'The failed text that was too long.');

        $changes = $this->summary->ofItem($item);

        self::assertSame('Our bag.', $changes[0]['old']);
        self::assertSame('The new text.', $changes[0]['new']);
    }

    #[Test]
    public function aSavedItemShowsWhatTheChangeLogKept(): void
    {
        $item = $this->item(ItemStatus::Applied, 'Our bag.', 'The proposed text.', 'The saved text.');

        self::assertSame('The saved text.', $this->summary->ofItem($item)[0]['new']);
    }

    /**
     * @return array<string, mixed>
     */
    private function item(ItemStatus $status, string $old, string $proposed, string $logged): array
    {
        return [
            'status' => $status->value,
            'payload' => json_encode([JobItemRepository::PROPOSED_CHANGES => [['field' => 'meta_description', 'old' => $old, 'new' => $proposed]]]),
            'changes' => json_encode([['field' => 'meta_description', 'old' => null, 'new' => $logged]]),
        ];
    }
}
