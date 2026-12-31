<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * What a prepared bulk update will do, as lines for the confirmation card. The same lines are kept
 * with the job, so its page says what the admin approved.
 */
class UpdateSummary
{
    public function __construct(
        private readonly ChangeDescriber $describer,
        private readonly TextJobPlanner $textJobPlanner
    ) {
    }

    /**
     * The job title when the AI gave none, in the words of the card
     *
     * @param array<string, mixed> $params The tool parameters, for the values as they were asked for
     */
    public function title(PreparedUpdate $update, array $params): string
    {
        return 'Bulk update: ' . $this->describer->describe(ProductChange::fromParams($params), $update->fileName);
    }

    /**
     * @param array<string, mixed> $params The tool parameters, for the values as they were asked for
     * @return list<string>
     */
    public function lines(PreparedUpdate $update, array $params): array
    {
        $textLines = $this->textLines($update);
        $count = count($update->productIds) > 0 ? count($update->productIds) : $update->matchCount;

        return array_values(array_filter(array_merge(
            [
                sprintf(
                    $this->firstLine($update, $count),
                    $count,
                    $this->describer->describe(ProductChange::fromParams($params), $update->fileName)
                ),
            ],
            array_slice($textLines, 0, 1),
            [
                $this->describer->scope($update->change),
                $count >= QueueUpdateAction::LARGE_UPDATE ? 'This is a large change. Check the examples carefully.' : null,
                $this->unmatchedLine($update),
                $this->emptyRowsLine($update),
            ],
            array_slice($textLines, 1)
        )));
    }

    /**
     * A text job writes, it does not change anything yet: "Changes 23 products" read as a contradiction
     * of "Nothing is saved until you approve it" on the line below
     */
    private function firstLine(PreparedUpdate $update, int $count): string
    {
        return match (true) {
            $update->change->textGeneration !== null && $count === 1 => 'The AI writes a text for 1 product in the background: %2$s',
            $update->change->textGeneration !== null => 'The AI writes texts for %1$d products in the background: %2$s',
            $count === 1 => 'Changes 1 product in the background: %2$s',
            default => 'Changes %1$d products in the background: %2$s',
        };
    }

    private function emptyRowsLine(PreparedUpdate $update): ?string
    {
        return match ($update->emptyRows) {
            0 => null,
            1 => '1 row in the file has no value and is skipped.',
            default => sprintf('%d rows in the file have no value and are skipped.', $update->emptyRows),
        };
    }

    private function unmatchedLine(PreparedUpdate $update): ?string
    {
        $count = count($update->unmatchedSkus);
        if ($count === 0) {
            return null;
        }

        return sprintf(
            $count === 1 ? '1 SKU in the file is not in your catalog and is skipped: %2$s' : '%1$d SKUs in the file are not in your catalog and are skipped, e.g. %2$s',
            $count,
            implode(', ', array_slice($update->unmatchedSkus, 0, PreviewSample::SIZE))
        );
    }

    /**
     * @return list<string>
     */
    private function textLines(PreparedUpdate $update): array
    {
        try {
            return $this->textJobPlanner->plan($update)?->lines() ?? [];
        } catch (BulkUpdateException) {
            return [];
        }
    }
}
