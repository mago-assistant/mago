<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Handler;

use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Api\Automation\AutomationException;
use MagoAssistant\Mago\Api\Automation\AutomationHandlerInterface;
use MagoAssistant\Mago\Api\Automation\PreviewableAutomationInterface;
use MagoAssistant\Mago\Api\Automation\RunResult;
use MagoAssistant\Mago\Api\Automation\RunStatus;
use MagoAssistant\Mago\Service\Job\JobRejectedException;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\AttributeValues;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\BulkUpdateException;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ChangeDescriber;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductChange;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductSelection;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductSelectorInterface;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductUpdateJobHandler;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\SelectionDescriber;
use Psr\Clock\ClockInterface;

/**
 * Watches a product selection and acts on the products that newly match it since the last run: tells
 * the recipients ("sold out since this morning"), or changes them ("disable Open Box products once sold
 * out"). A product that stops matching and matches again later counts as new again.
 *
 * A change runs as a background job, approved by the automation's owner when it was set up. When a run
 * would change more products than an unattended run may, the changes wait in the job for an admin to
 * approve them, which protects against a failed import making everything match at once.
 */
class ProductWatchHandler implements AutomationHandlerInterface, PreviewableAutomationInterface
{
    public const TYPE = 'product_watch';

    /** What to do with the products that newly match; not "action", which names the tool action */
    public const ON_MATCH = 'on_match';
    public const ACTION_NOTIFY = 'notify';
    public const ACTION_UPDATE = 'update';

    /** Report once a day what newly matched since the last report, instead of after every run */
    public const DIGEST = 'digest';
    public const DIGEST_DAILY = 'daily';

    private const STATE_MATCHING = 'matching';
    private const STATE_DIGEST_PENDING = 'digest_pending';
    private const STATE_DIGEST_SENT_AT = 'digest_sent_at';
    private const DIGEST_SECONDS = 86400;
    private const MAX_TRACKED = 5000;
    private const CHANGE_KEYS = ['set_values', 'adjust_price', 'categories', 'store_id'];
    private const ACL_SALES = 'Magento_Sales::sales';

    public function __construct(
        private readonly ProductSelectorInterface $selector,
        private readonly AttributeValues $attributeValues,
        private readonly SelectionDescriber $selectionDescriber,
        private readonly ChangeDescriber $changeDescriber,
        private readonly ProductTable $productTable,
        private readonly UnattendedChanges $unattendedChanges,
        private readonly ClockInterface $clock
    ) {
    }

    public function normalise(array $definition): array
    {
        try {
            $selection = ProductSelection::fromParams(is_array($definition['selection'] ?? null) ? $definition['selection'] : []);
            $matching = $this->selector->count($selection, 0);
            if ($matching > self::MAX_TRACKED) {
                throw AutomationException::because(sprintf(
                    '%s products match right now, more than the %s a product watch follows. Ask the admin to narrow what it '
                    . 'watches before setting it up.',
                    number_format($matching),
                    number_format(self::MAX_TRACKED)
                ));
            }
            $action = (string)($definition[self::ON_MATCH] ?? self::ACTION_NOTIFY);
            if (!in_array($action, [self::ACTION_NOTIFY, self::ACTION_UPDATE], true)) {
                throw AutomationException::because('on_match must be "notify" or "update".');
            }
            $digest = $definition[self::DIGEST] ?? null;
            if ($digest !== null && ($digest !== self::DIGEST_DAILY || $action !== self::ACTION_NOTIFY)) {
                throw AutomationException::because('digest can only be "daily", and only with on_match "notify".');
            }

            return array_filter([
                'selection' => $selection->toArray(),
                self::ON_MATCH => $action,
                'change' => $action === self::ACTION_UPDATE ? $this->checkedChange($definition['change'] ?? null) : null,
                self::DIGEST => $digest,
            ], static fn (mixed $value): bool => $value !== null);
        } catch (BulkUpdateException $exception) {
            throw AutomationException::because($exception->getMessage());
        }
    }

    public function describe(array $definition): string
    {
        try {
            $selection = $this->selectionDescriber->describe(ProductSelection::fromParams($definition['selection'] ?? []));
            $change = ($definition[self::ON_MATCH] ?? '') === self::ACTION_UPDATE
                ? $this->changeDescriber->describe(ProductChange::fromParams($definition['change'] ?? []))
                : '';
        } catch (BulkUpdateException $exception) {
            return (string)__('Its settings can no longer be read: %1 Ask Mago in the chat to set it up again.', $exception->getMessage());
        }

        if ($change === '' && ($definition[self::DIGEST] ?? null) === self::DIGEST_DAILY) {
            return (string)__('Watches %1. Products that newly match are collected on every check and sent in one message, at most once every 24 hours.', $selection);
        }

        return $change === ''
            ? (string)__('Watches %1, and reports the ones that newly match.', $selection)
            : (string)__('Watches %1, and changes the ones that newly match: %2.', $selection, $change);
    }

    public function getRequiredAclResources(array $definition): array
    {
        return array_values(array_merge(
            [ProductUpdateJobHandler::ACL_PRODUCTS],
            ($definition[self::ON_MATCH] ?? '') === self::ACTION_UPDATE ? [ProductUpdateJobHandler::ACL_UPDATE_ATTRIBUTES] : [],
            isset($definition['selection']['top_sellers']) ? [self::ACL_SALES] : []
        ));
    }

    public function preview(array $definition): string
    {
        $count = count($this->selector->select(ProductSelection::fromParams($definition['selection'] ?? []), 0, self::MAX_TRACKED));
        if (($definition[self::ON_MATCH] ?? '') !== self::ACTION_UPDATE) {
            return (string)__('Right now %1 products match.', $count);
        }

        return (string)__('Right now %1 products match, so the first run would change them.', $count)
            . ($this->unattendedChanges->isOverLimit($count)
                ? ' ' . (string)__('That is more than the %1 one run changes on its own, so those changes will wait for your approval as a background job first.', $this->unattendedChanges->limit())
                : '');
    }

    public function run(Automation $automation): RunResult
    {
        $selection = ProductSelection::fromParams($automation->definition['selection'] ?? []);
        $storeId = (int)($automation->definition['change']['store_id'] ?? ProductChange::STORE_ALL);
        $count = $this->selector->count($selection, $storeId);
        if ($count > self::MAX_TRACKED) {
            $summary = (string)__(
                '%1 products match, more than the %2 a product watch follows. Nothing was changed or reported and the watch is paused. Ask Mago in the chat to narrow what it watches, then click Resume.',
                number_format($count),
                number_format(self::MAX_TRACKED)
            );

            return new RunResult(RunStatus::NeedsAttention, $summary, (string)__('%1 needs you', $automation->name), $summary, shouldPause: true);
        }
        $matching = $this->selector->select($selection, $storeId, self::MAX_TRACKED);
        $previous = $automation->state[self::STATE_MATCHING] ?? null;
        $new = is_array($previous) ? array_values(array_diff($matching, array_map('intval', $previous))) : $matching;
        $state = [self::STATE_MATCHING => $matching];
        if (($automation->definition[self::DIGEST] ?? null) === self::DIGEST_DAILY && is_array($previous)) {
            return $this->digest($automation, $new, $matching, $state);
        }

        if ($new === []) {
            return new RunResult(RunStatus::NothingToDo, (string)__('No product newly matches.'), state: $state);
        }
        $isUpdating = ($automation->definition[self::ON_MATCH] ?? '') === self::ACTION_UPDATE;
        if (!is_array($previous) && !$isUpdating) {
            return $this->startWatching($automation, $matching, $state);
        }

        return $isUpdating
            ? $this->update($automation, $new, $state)
            : $this->report($automation, $new, $state);
    }

    /**
     * The first run of a report only notes what matches already, so the admin is not sent everything
     * that was sold out before the watch began
     *
     * @param list<int> $matching
     * @param array<string, mixed> $state
     */
    private function startWatching(Automation $automation, array $matching, array $state): RunResult
    {
        $count = count($matching);
        $message = (string)($count === 1 ? __('Started watching %2. 1 product matches right now; from now on you hear about every product that newly matches.',
            $count,
            $this->describeSelection($automation)) : __('Started watching %2. %1 products match right now; from now on you hear about every product that newly matches.',
            $count,
            $this->describeSelection($automation)));

        return new RunResult(RunStatus::Succeeded, $message, (string)__('%1 is watching', $automation->name), $message, state: $state);
    }

    /**
     * @param list<int> $new
     * @param array<string, mixed> $state
     */
    private function report(Automation $automation, array $new, array $state): RunResult
    {
        $count = count($new);

        return new RunResult(
            RunStatus::Succeeded,
            (string)($count === 1 ? __('1 product newly matches: %2', $count, $this->productTable->names($new)) : __('%1 products newly match: %2', $count, $this->productTable->names($new))),
            (string)__('%1: %2', $automation->name, (string)($count === 1 ? __('1 product', $count) : __('%1 products', $count))),
            (string)($count === 1 ? __('This product is new in your selection (%2):',
                $count,
                $this->describeSelection($automation)) : __('These %1 products are new in your selection (%2):',
                $count,
                $this->describeSelection($automation))) . "\n\n" . $this->productTable->markdown($new),
            state: $state
        );
    }

    /**
     * Collects what newly matches and reports it at most once a day. Products that no longer match by
     * then are left out: they are not sold out anymore, or whatever the selection says.
     *
     * @param list<int> $new
     * @param list<int> $matching
     * @param array<string, mixed> $state
     */
    private function digest(Automation $automation, array $new, array $matching, array $state): RunResult
    {
        $earlier = array_map('intval', (array)($automation->state[self::STATE_DIGEST_PENDING] ?? []));
        $pending = array_values(array_intersect(array_unique(array_merge($earlier, $new)), $matching));
        $sentAt = (int)($automation->state[self::STATE_DIGEST_SENT_AT] ?? 0);
        $now = $this->clock->now()->getTimestamp();
        $isDue = $now - $sentAt >= self::DIGEST_SECONDS;

        if ($pending === [] || !$isDue) {
            $count = count($pending);
            $summary = $count === 0
                ? (string)__('No product newly matches.')
                : (string)($count === 1 ? __('1 product waits for the daily summary.', $count) : __('%1 products wait for the daily summary.', $count));

            return new RunResult(
                $count === 0 ? RunStatus::NothingToDo : RunStatus::Succeeded,
                $summary,
                state: $state + [self::STATE_DIGEST_PENDING => $pending, self::STATE_DIGEST_SENT_AT => $sentAt]
            );
        }

        return $this->report($automation, $pending, $state + [self::STATE_DIGEST_PENDING => [], self::STATE_DIGEST_SENT_AT => $now]);
    }

    /**
     * @param list<int> $new
     * @param array<string, mixed> $state
     */
    private function update(Automation $automation, array $new, array $state): RunResult
    {
        $count = count($new);
        $asked = ProductChange::fromParams($automation->definition['change'] ?? []);
        $change = $asked->withValues($this->attributeValues->normalise($asked->values));
        $description = $this->changeDescriber->describe($asked);
        try {
            $queued = $this->unattendedChanges->queue(
                $automation,
                array_fill_keys($new, $change),
                UnattendedChanges::definition($change, [
                    (string)($count === 1 ? __('Changes 1 product: %2', $count, $description) : __('Changes %1 products: %2', $count, $description)),
                    $this->changeDescriber->scope($change),
                ])
            );
        } catch (JobRejectedException $exception) {
            return $this->cannotQueue($automation, $exception, $new);
        }

        $intro = (string)($count === 1 ? __('This product is new in your selection (%2): %3.',
            $count,
            $this->describeSelection($automation),
            $description) : __('These %1 products are new in your selection (%2): %3.',
            $count,
            $this->describeSelection($automation),
            $description));

        return $queued->awaitsApproval
            ? new RunResult(
                RunStatus::WaitingForApproval,
                (string)__(
                    '%1 products newly match, more than the %2 one run changes on its own. The changes wait for your approval in job #%3.',
                    $count,
                    $this->unattendedChanges->limit(),
                    $queued->jobId
                ),
                (string)__('%1: %2 changes wait for your approval', $automation->name, $count),
                $intro . "\n\n" . $this->productTable->markdown($new) . "\n\n"
                    . (string)__('Nothing was changed yet.'),
                jobId: $queued->jobId,
                state: $state
            )
            : new RunResult(
                RunStatus::Succeeded,
                (string)($count === 1 ? __('Changing 1 product in job #%2: %3',
                    $count,
                    $queued->jobId,
                    $this->productTable->names($new)) : __('Changing %1 products in job #%2: %3',
                    $count,
                    $queued->jobId,
                    $this->productTable->names($new))),
                (string)__('%1: %2', $automation->name, (string)($count === 1 ? __('1 product changed', $count) : __('%1 products changed', $count))),
                $intro . "\n\n" . $this->productTable->markdown($new) . "\n\n"
                    . (string)__('The old values are kept in the Change Log of job #%1.', $queued->jobId),
                jobId: $queued->jobId,
                state: $state
            );
    }

    /**
     * Not even a job waiting for approval can take this: change nothing and stop until an admin looked
     *
     * @param list<int> $new
     */
    private function cannotQueue(Automation $automation, JobRejectedException $exception, array $new): RunResult
    {
        $summary = (string)__(
            'Nothing was changed and the automation is paused: %1 To go ahead, fix that and click Resume. To change what it selects, ask Mago in the chat.',
            $exception->getMessage()
        );

        return new RunResult(
            RunStatus::NeedsAttention,
            $summary,
            (string)__('%1 needs you', $automation->name),
            $summary . "\n\n" . $this->productTable->markdown($new),
            shouldPause: true
        );
    }

    private function describeSelection(Automation $automation): string
    {
        return $this->selectionDescriber->describe(ProductSelection::fromParams($automation->definition['selection'] ?? []));
    }

    /**
     * @return array<string, mixed>
     * @throws BulkUpdateException
     */
    private function checkedChange(mixed $change): array
    {
        $params = array_intersect_key(is_array($change) ? $change : [], array_flip(self::CHANGE_KEYS));
        $parsed = ProductChange::fromParams($params);
        if ($parsed->priceAdjustment !== null) {
            $this->attributeValues->attribute($parsed->priceAdjustment->attribute);
        }
        $this->attributeValues->normalise($parsed->values);

        return $params;
    }
}
