<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\ResourceModel\Job;

use MagoAssistant\Mago\Model\Job\JobView;
use Magento\Framework\Api\Search\SearchResultInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;

/**
 * The collection behind the Background Jobs grid. The definition is left out: the grid never shows
 * it and it can be large.
 */
class Grid extends SearchResult implements SearchResultInterface
{
    private const GRID_COLUMNS = [
        'entity_id',
        'type',
        'admin_user_id',
        'conversation_id',
        'title',
        'status',
        'status_message',
        'total_items',
        'applied_items',
        'failed_items',
        'skipped_items',
        'unverified_items',
        'proposed_items',
        'ai_tokens_used',
        'created_at',
        'started_at',
        'finished_at',
        'starts_at',
    ];

    private const ATTENTION_FIELD = 'attention_items';

    /** The "Show" filter: one of the JobView cases, so the counts above the grid open the same list */
    public const VIEW_FIELD = 'view';
    private const ATTENTION_EXPRESSION = 'main_table.proposed_items + main_table.failed_items + main_table.unverified_items';

    private const JOINED_FIELDS = [
        'approved_by' => 'admin_user.username',
    ];

    protected function _initSelect(): self
    {
        parent::_initSelect();

        $this->getSelect()
            ->reset(Select::COLUMNS)
            ->columns(self::GRID_COLUMNS, 'main_table')
            ->columns([self::ATTENTION_FIELD => new \Zend_Db_Expr(self::ATTENTION_EXPRESSION)])
            ->joinLeft(
                ['admin_user' => $this->getTable('admin_user')],
                'main_table.admin_user_id = admin_user.user_id',
                ['approved_by' => 'admin_user.username']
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
        if ($field === self::ATTENTION_FIELD) {
            $this->getSelect()->where($this->_getConditionSql(self::ATTENTION_EXPRESSION, $condition));

            return $this;
        }
        if ($field === self::VIEW_FIELD) {
            $view = JobView::tryFrom((string)(is_array($condition) ? ($condition['eq'] ?? '') : $condition));
            if ($view !== null) {
                $this->getSelect()->where($view->condition('main_table'));
            }

            return $this;
        }
        if (is_string($field) && !str_contains($field, '.')) {
            $field = self::JOINED_FIELDS[$field] ?? 'main_table.' . $field;
        }

        return parent::addFieldToFilter($field, $condition);
    }
}
