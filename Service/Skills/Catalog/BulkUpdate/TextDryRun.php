<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Service\Automation\ScheduledRunContext;

/**
 * Before a text job is confirmed, the AI writes the texts of the first few products for real, so
 * the admin judges actual texts instead of a promise. Nothing is saved; the texts are kept for the
 * card and the job. A plan that already had its dry run is not written again, so previewing the same
 * request twice costs nothing extra. A scheduled question gets no dry run: nobody reads it, and it
 * can never queue the job.
 */
class TextDryRun
{
    public const SIZE = 5;

    public function __construct(
        private readonly TextGenerationStep $step,
        private readonly DryRunTextsInterface $texts,
        private readonly ScheduledRunContext $scheduledRun
    ) {
    }

    /**
     * @return list<DryRunText>
     * @throws BulkUpdateException When the AI cannot be asked
     */
    public function run(PreparedUpdate $update, int $adminUserId): array
    {
        if ($update->change->textGeneration === null || $this->scheduledRun->isActive()) {
            return [];
        }
        $stored = $this->texts->forPlan($update->planId);
        if ($stored !== []) {
            return array_values($stored);
        }

        $texts = array_map(
            fn (int $productId): DryRunText => $this->step->write($adminUserId, $productId, $update->change),
            $this->productsToWrite($update)
        );
        $this->texts->save($update->planId, $texts);

        return $texts;
    }

    /**
     * The first products that get a text, looked up one by one and no further than needed: a
     * selection can hold a thousand products
     *
     * @return list<int>
     */
    private function productsToWrite(PreparedUpdate $update): array
    {
        $productIds = [];
        foreach ($update->productIds as $productId) {
            if (count($productIds) === self::SIZE) {
                break;
            }
            if (!$this->step->keepsExistingText($productId, $update->change)) {
                $productIds[] = $productId;
            }
        }

        return $productIds;
    }
}
