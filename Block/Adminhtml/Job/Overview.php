<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Block\Adminhtml\Job;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use MagoAssistant\Mago\Model\Job\JobView;
use MagoAssistant\Mago\Model\Job\JobViewCounts;
use MagoAssistant\Mago\Model\ResourceModel\Job\Grid;

/**
 * The counts above the Background Jobs grid; each opens the grid filtered on it
 */
class Overview extends Template
{
    public const LISTING_FILTERS = 'mago_jobs_listing.mago_jobs_listing.listing_top.listing_filters';

    /** @var array<string, int>|null */
    private ?array $counts = null;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly JobViewCounts $jobViewCounts,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return list<array{view: string, label: string, count: int, isUrgent: bool}>
     */
    public function getViews(): array
    {
        $this->counts ??= $this->jobViewCounts->all();

        return array_map(
            fn (JobView $view): array => [
                'view' => $view->value,
                'label' => $view->label(),
                'count' => $this->counts[$view->value] ?? 0,
                'isUrgent' => in_array($view, [JobView::WaitingForApproval, JobView::WithProblems], true) && ($this->counts[$view->value] ?? 0) > 0,
            ],
            JobView::cases()
        );
    }

    public function getViewField(): string
    {
        return Grid::VIEW_FIELD;
    }
}
