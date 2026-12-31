<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\ResourceModel\ChangeLog;

use Magento\Framework\Api\Search\SearchResultInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;

/**
 * The collection behind the Change Log grid
 */
class Grid extends SearchResult implements SearchResultInterface
{
    private const GRID_COLUMNS = [
        'entity_id',
        'source',
        'admin_user_id',
        'conversation_id',
        'job_id',
        'entity_type',
        'entity_ref',
        'entity_label',
        'store_id',
        'status',
        'message',
        'changes',
        'created_at',
    ];

    private const JOINED_FIELDS = [
        'approved_by' => 'admin_user.username',
        'job_title' => 'job.title',
    ];

    protected function _initSelect(): self
    {
        parent::_initSelect();

        $this->getSelect()
            ->reset(Select::COLUMNS)
            ->columns(self::GRID_COLUMNS, 'main_table')
            ->joinLeft(
                ['admin_user' => $this->getTable('admin_user')],
                'main_table.admin_user_id = admin_user.user_id',
                ['approved_by' => 'admin_user.username']
            )
            ->joinLeft(
                ['job' => $this->getTable('mago_job')],
                'main_table.job_id = job.entity_id',
                ['job_title' => 'job.title']
            );

        return $this;
    }

    /**
     * @param string $field
     * @param mixed $condition
     * @return $this
     */
    public function addFieldToFilter($field, $condition = null): self
    {
        if (is_string($field) && !str_contains($field, '.')) {
            $field = self::JOINED_FIELDS[$field] ?? 'main_table.' . $field;
        }

        return parent::addFieldToFilter($field, $condition);
    }
}
