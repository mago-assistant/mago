<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\ResourceModel\Automation;

use Magento\Framework\Api\Search\SearchResultInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;

/**
 * The collection behind the Automations grid
 */
class Grid extends SearchResult implements SearchResultInterface
{
    private const GRID_COLUMNS = [
        'entity_id',
        'admin_user_id',
        'name',
        'type',
        'schedule',
        'status',
        'status_message',
        'next_run_at',
        'last_run_at',
        'last_run_status',
        'created_at',
    ];

    private const JOINED_FIELDS = [
        'owner' => 'admin_user.username',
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
                ['owner' => 'admin_user.username']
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
