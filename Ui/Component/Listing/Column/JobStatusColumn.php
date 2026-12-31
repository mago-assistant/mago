<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Ui\Component\Listing\Column;

use Magento\Framework\Escaper;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Service\Job\JobDisplayStatus;

/**
 * The job status as the same badge the job page shows, "Completed with problems" included
 */
class JobStatusColumn extends Column
{
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly Escaper $escaper,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    public function prepareDataSource(array $dataSource): array
    {
        $name = (string)$this->getData('name');
        $dataSource['data']['items'] = array_map(
            fn (array $item): array => [$name => $this->badge($item)] + $item,
            $dataSource['data']['items'] ?? []
        );

        return $dataSource;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function badge(array $item): string
    {
        $status = JobStatus::tryFrom((string)($item['status'] ?? ''));
        if ($status === null) {
            return $this->escaper->escapeHtml((string)($item['status'] ?? ''));
        }

        $display = JobDisplayStatus::of($status, [
            ItemStatus::Failed->value => (int)($item['failed_items'] ?? 0),
            ItemStatus::Unverified->value => (int)($item['unverified_items'] ?? 0),
            ItemStatus::Proposed->value => (int)($item['proposed_items'] ?? 0),
        ]);

        $message = trim((string)($item['status_message'] ?? ''));

        return sprintf(
            '<span class="mago-job-status is-%s">%s</span>%s',
            $this->escaper->escapeHtmlAttr($display->code),
            $this->escaper->escapeHtml($display->label),
            $message === '' ? '' : '<span class="mago-job-status-note">' . $this->escaper->escapeHtml($message) . '</span>'
        );
    }
}
