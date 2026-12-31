<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Model\Config\JobsConfig;

class TextJobPlanner
{
    public function __construct(
        private readonly TextGenerationStep $step,
        private readonly JobsConfig $jobsConfig
    ) {
    }

    /**
     * @throws BulkUpdateException When the attribute cannot take a written text
     */
    public function plan(PreparedUpdate $update): ?TextJobPlan
    {
        $generation = $update->change->textGeneration;
        if ($generation === null) {
            return null;
        }

        $keeping = count(array_filter(
            $update->productIds,
            fn (int $productId): bool => $this->step->keepsExistingText($productId, $update->change)
        ));

        return new TextJobPlan(
            $this->step->rules($generation, $update->change->storeId),
            count($update->productIds) - $keeping,
            $keeping,
            $this->jobsConfig->aiTokenBudget(),
            $generation->isReviewed
        );
    }
}
