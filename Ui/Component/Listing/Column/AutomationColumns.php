<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Ui\Component\Listing\Column;

use Magento\Framework\Escaper;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;
use MagoAssistant\Mago\Api\Automation\AutomationException;
use MagoAssistant\Mago\Api\Automation\AutomationStatus;
use MagoAssistant\Mago\Api\Automation\RunStatus;
use MagoAssistant\Mago\Api\Automation\Schedule;
use MagoAssistant\Mago\Service\Automation\AutomationTypes;

/**
 * The cells of the Automations grid an admin reads in words: the kind of automation, the schedule,
 * the status and the last result as badges. Which one a column shows is set by its "show" argument.
 */
class AutomationColumns extends Column
{
    public const SHOW_TYPE = 'type';
    public const SHOW_SCHEDULE = 'schedule';
    public const SHOW_STATUS = 'status';
    public const SHOW_LAST_RESULT = 'last_result';

    /** The value as stored, kept next to the cell for the columns that render after this one */
    public const RAW_PREFIX = 'raw_';

    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly Escaper $escaper,
        private readonly Json $json,
        private readonly AutomationTypes $types,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    public function prepareDataSource(array $dataSource): array
    {
        $name = (string)$this->getData('name');
        $show = (string)$this->getData('show');
        $dataSource['data']['items'] = array_map(
            fn (array $item): array => [$name => $this->cell($show, $item), self::RAW_PREFIX . $name => $item[$name] ?? null] + $item,
            $dataSource['data']['items'] ?? []
        );

        return $dataSource;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function cell(string $show, array $item): string
    {
        return match ($show) {
            self::SHOW_TYPE => $this->escaper->escapeHtml($this->types->label((string)($item['type'] ?? ''))),
            self::SHOW_SCHEDULE => $this->escaper->escapeHtml($this->schedule((string)($item['schedule'] ?? ''))),
            self::SHOW_STATUS => $this->statusBadge($item),
            default => $this->lastResultBadge((string)($item['last_run_status'] ?? '')),
        };
    }

    private function schedule(string $json): string
    {
        try {
            $schedule = $this->json->unserialize($json);

            return is_array($schedule) ? Schedule::fromArray($schedule)->describe() : '';
        } catch (AutomationException|\InvalidArgumentException) {
            return '';
        }
    }

    /**
     * @param array<string, mixed> $item
     */
    private function statusBadge(array $item): string
    {
        $status = AutomationStatus::tryFrom((string)($item['status'] ?? '')) ?? AutomationStatus::Paused;
        $message = trim((string)($item['status_message'] ?? ''));

        return sprintf(
            '<span class="mago-job-status is-%s">%s</span>%s',
            $status === AutomationStatus::Active ? 'completed' : 'paused',
            $this->escaper->escapeHtml($status->label()),
            $message === '' ? '' : '<span class="mago-job-status-note">' . $this->escaper->escapeHtml($message) . '</span>'
        );
    }

    private function lastResultBadge(string $status): string
    {
        $runStatus = RunStatus::tryFrom($status);
        if ($runStatus === null) {
            return $this->escaper->escapeHtml((string)__('Not run yet'));
        }

        $tone = match ($runStatus) {
            RunStatus::Succeeded, RunStatus::NothingToDo => 'completed',
            RunStatus::NeedsAttention, RunStatus::StillFailing => 'paused',
            RunStatus::WaitingForApproval => 'waiting_for_approval',
            RunStatus::Failed => 'failed',
            RunStatus::Running => 'running',
        };

        return sprintf('<span class="mago-job-status is-%s">%s</span>', $tone, $this->escaper->escapeHtml($runStatus->label()));
    }
}
