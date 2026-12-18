<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Api\Job\NewJob;
use MagoAssistant\Mago\Api\Job\NewJobItem;
use MagoAssistant\Mago\Api\Skill\CautionedActionInterface;
use MagoAssistant\Mago\Api\Skill\ValidatingActionInterface;
use MagoAssistant\Mago\Service\Job\JobGuard;
use MagoAssistant\Mago\Service\Job\JobSummary;
use MagoAssistant\Mago\Service\Job\JobRejectedException;
use MagoAssistant\Mago\Service\Job\JobScheduler;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;

/**
 * Queues an approved bulk update as a background job. The plan_id from preview_update binds the
 * approval to the products and change the admin saw: when the selection or the change differs at
 * confirmation, nothing is queued and the admin is asked to preview again.
 */
class QueueUpdateAction implements CautionedActionInterface, ValidatingActionInterface
{
    /**
     * After the confirmation the AI no longer sees its own preview, and the job may already be
     * changing the products; without this it previews again and reports a change as a mistake
     */
    /**
     * Kept in the stored result, not in the instructions: those reach the AI only in the turn the
     * tool runs, and the admin asks how to undo a job turns later
     */
    private const UNDO_HINT = 'A finished job can be undone: "Undo These Changes" on the job page makes a new job that puts '
        . 'back the values from before, and it waits for the admin\'s approval. Point the admin there when they ask how '
        . 'to undo it; do not propose a reverse change by hand.';

    private const APPROVED_NOTE = 'The admin saw the preview on the confirmation card and approved exactly the lines in '
        . 'approved_by_admin. Describe the change from those lines. The job runs in the background and may already '
        . 'have changed products, so do not run preview_update again and do not say a preview was skipped.';

    public const LARGE_UPDATE = 50;

    private const MAX_TITLE_LENGTH = 120;

    public function __construct(
        private readonly UpdatePreparer $preparer,
        private readonly PreviewSample $sample,
        private readonly JobScheduler $jobScheduler,
        private readonly ProductCatalogInterface $catalog,
        private readonly TextJobPlanner $textJobPlanner,
        private readonly PrivacyService $privacyService,
        private readonly UpdateSummary $summary,
        private readonly SecureAdminUrl $secureAdminUrl,
        private readonly DryRunTextsInterface $dryRunTexts,
        private readonly StartTime $startTime
    ) {
    }

    public function getName(): string
    {
        return 'queue_update';
    }

    public function getDescription(): string
    {
        return 'Run a previewed bulk update in the background. Pass the same parameters as preview_update, its '
            . 'plan_id, and a short title';
    }

    public function getParameterSchema(): array
    {
        return BulkUpdateParameters::update() + [
            'plan_id' => ['type' => 'string', 'description' => 'The plan_id preview_update returned'],
            'title' => ['type' => 'string', 'description' => 'Short title for the job, e.g. "Disable sold-out Open Box products"'],
            StartTime::PARAM => [
                'type' => 'string',
                'description' => 'Only when the admin asks to run it later: the date and time to start, in the store\'s time, as '
                    . 'YYYY-MM-DD HH:MM; at least 5 minutes and at most 30 days ahead. Leave out to start right away.',
            ],
        ];
    }

    public function getAclResource(): ?string
    {
        return ProductUpdateJobHandler::ACL_UPDATE_ATTRIBUTES;
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function getFieldClassification(): array
    {
        return [
            'success' => [PiiClass::PUBLIC],
            'error' => [PiiClass::PUBLIC],
            'job_id' => [PiiClass::PUBLIC],
            'job_url' => [PiiClass::TOKENISE, 'url'],
            'product_count' => [PiiClass::PUBLIC],
            'message' => [PiiClass::PUBLIC],
            'approved_by_admin' => [PiiClass::PUBLIC],
            'note' => [PiiClass::PUBLIC],
            'undo' => [PiiClass::PUBLIC],
        ];
    }

    public function getInstructions(): string
    {
        return 'Say the update is queued as job #job_id and starts in the background in a moment; the card under the answer follows it. Link the job '
            . 'as [job #job_id](job_url), where the admin can follow, pause or cancel it. When it starts later, say when, '
            . 'from the message, instead of "in a moment".';
    }

    public function findRefusal(array $params): ?array
    {
        if (isset($params['values_from_file']) && !isset($params['_admin_user_id'])) {
            return null;
        }

        try {
            $refusal = $this->refusal($this->preparer->prepare($params, $this->adminUserId($params)), $params);
        } catch (BulkUpdateException $exception) {
            $refusal = $exception->getMessage();
        }

        return $refusal === null ? null : ['error' => $refusal];
    }

    public function getCautions(array $params, int $adminUserId): array
    {
        try {
            $update = $this->preparer->prepare($params, $adminUserId);
            $summary = $this->summaryLines($update, $params);
        } catch (BulkUpdateException) {
            return [];
        }

        return array_values(array_merge(
            $summary,
            $this->sample->lines($update),
            ['Old values are kept in the Change Log. Follow, pause or cancel the job under Stores > Mago Assistant > Background Jobs.']
        ));
    }

    public function execute(array $params, int $adminUserId): array
    {
        try {
            $update = $this->preparer->prepare($params, $adminUserId);
            $refusal = $this->refusal($update, $params);
            if ($refusal !== null) {
                return ['error' => $refusal];
            }
            $textPlan = $this->textJobPlanner->plan($update);
            if ($textPlan !== null && $textPlan->productsToWrite === 0) {
                return ['error' => 'Every selected product already has text. Ask to replace existing text to rewrite it.'];
            }
            $approved = array_merge($this->summaryLines($update, $params), $this->sample->lines($update));
            $startsAt = $this->startTime->fromParams($params);
            $jobId = $this->jobScheduler->queue($this->newJob($update, $params, $adminUserId, $textPlan, $this->summaryLines($update, $params), $startsAt));
        } catch (BulkUpdateException|JobRejectedException $exception) {
            return ['error' => $exception->getMessage()];
        }

        return [
            'success' => true,
            'job_id' => $jobId,
            'job_url' => $this->secureAdminUrl->getUrl('mago/jobs/view', ['id' => $jobId]),
            'product_count' => count($update->productIds),
            'message' => sprintf(
                count($update->productIds) === 1 ? 'Queued job #%d for 1 product.' : 'Queued job #%d for %d products.',
                $jobId,
                count($update->productIds)
            ) . ($startsAt === null ? '' : ' ' . $this->startTime->describe($startsAt)),
            'approved_by_admin' => $approved,
            'note' => self::APPROVED_NOTE,
            'undo' => self::UNDO_HINT,
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function adminUserId(array $params): ?int
    {
        return isset($params['_admin_user_id']) ? (int)$params['_admin_user_id'] : null;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function refusal(PreparedUpdate $update, array $params): ?string
    {
        $this->startTime->fromParams($params);

        return match (true) {
            $update->change->textGeneration !== null && $update->productIds !== [] && !$this->dryRunTexts->has($update->planId) =>
                'No dry run is kept for this plan: preview_update writes example texts for the admin, and they are kept for '
                . 'two hours. Run preview_update again and show the admin its texts before queueing.',
            $update->isOverLimit() => sprintf(
                '%d products match, more than the limit of %d per bulk update. Narrow the selection, or raise the limit under '
                    . 'Stores > Configuration > Mago Assistant > General > Background Jobs.',
                $update->matchCount,
                $update->limit
            ),
            $update->productIds === [] => 'No products match this selection, so there is nothing to change.',
            ($params['plan_id'] ?? '') !== $update->planId => sprintf(
                'The products or the change differ from the preview (%d products match now). Run preview_update '
                . 'again and show the admin the new preview before queueing.',
                $update->matchCount
            ),
            default => null,
        };
    }

    /**
     * What the card and the job page say the update does; when it starts later, that comes right after
     * the first line, before cost and rules, because it changes what Allow means
     *
     * @param array<string, mixed> $params
     * @return list<string>
     * @throws BulkUpdateException
     */
    private function summaryLines(PreparedUpdate $update, array $params): array
    {
        $startsAt = $this->startTime->fromParams($params);
        $lines = $this->summary->lines($update, $params);

        return $startsAt === null
            ? array_values($lines)
            : array_values(array_merge(array_slice($lines, 0, 1), [$this->startTime->describe($startsAt)], array_slice($lines, 1)));
    }

    /**
     * An item's own values, and for a product the dry run wrote a text for: that text, which the
     * admin saw on the card, instead of a new one
     *
     * @param array<int, DryRunText> $dryRun The plan's dry-run texts, read once for the whole job
     * @return array<string, mixed>
     */
    private function itemPayload(PreparedUpdate $update, int $productId, array $dryRun): array
    {
        $text = $dryRun[$productId] ?? null;

        return array_filter([
            'values' => $update->valuesFor($productId),
            TextGenerationStep::DRY_RUN_TEXT => $text !== null && $text->isUsable() ? $text->text : null,
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string> $summary
     */
    private function newJob(
        PreparedUpdate $update,
        array $params,
        int $adminUserId,
        ?TextJobPlan $textPlan,
        array $summary,
        ?\DateTimeImmutable $startsAt
    ): NewJob
    {
        $title = trim((string)($params['title'] ?? ''));
        $labels = $this->catalog->labels($update->productIds);

        $dryRun = $update->change->textGeneration === null ? [] : $this->dryRunTexts->forPlan($update->planId);

        return new NewJob(
            ProductUpdateJobHandler::TYPE,
            $adminUserId,
            mb_substr($title === '' ? $this->summary->title($update, $params) : $title, 0, self::MAX_TITLE_LENGTH),
            array_filter([
                JobGuard::MAX_FAILURE_RATIO => $textPlan === null ? null : TextJobPlan::MAX_FAILURE_RATIO,
                JobSummary::KEY => $summary,
            ]) + $update->definition(),
            array_map(
                fn (int $productId): NewJobItem => new NewJobItem(
                    ProductUpdateJobHandler::ENTITY_TYPE,
                    (string)$productId,
                    $this->itemPayload($update, $productId, $dryRun),
                    $labels[$productId]['sku'] ?? ''
                ),
                $update->productIds
            ),
            $this->privacyService->currentConversationId(),
            null,
            $textPlan?->tokenBudget,
            false,
            $startsAt
        );
    }
}
