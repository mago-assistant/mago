<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Sales\OrderManager\Document;

use Magento\Sales\Model\ResourceModel\Order\Status\History\CollectionFactory;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Time\StoreTime;

/**
 * The status history of an order: what happened to it, and what staff and other systems wrote about it.
 */
class OrderHistory
{
    /**
     * A comment a customer may have written gets a field of its own, so its text never reaches the model:
     * that is where a prompt injection would come in.
     */
    public const FIELD_CLASSIFICATION = [
        'comment' => [PiiClass::PUBLIC],
        'customer_comment' => [PiiClass::TOKENISE, 'customertext'],
    ];

    public const LIMIT = 20;

    public function __construct(
        private readonly CollectionFactory $historyCollectionFactory,
        private readonly StoreTime $storeTime
    ) {
    }

    /**
     * @return list<array<string, string>> Newest first
     */
    public function ofOrder(int $orderId): array
    {
        $collection = $this->historyCollectionFactory->create();
        $collection->addFieldToFilter('parent_id', ['eq' => $orderId]);
        $collection->setOrder('created_at', 'DESC');
        $collection->setOrder('entity_id', 'DESC');
        $collection->setPageSize(self::LIMIT);

        $history = [];
        foreach ($collection as $entry) {
            $row = $entry->getData();
            $comment = trim((string)($row['comment'] ?? ''));
            $field = $this->mayBeWrittenByCustomer($row) ? 'customer_comment' : 'comment';

            $history[] = [
                'date' => $this->storeTime->toLocal((string)($row['created_at'] ?? '')),
                'status' => (string)($row['status'] ?? ''),
            ] + ($comment === '' ? [] : [$field => $comment]);
        }

        return $history;
    }

    /**
     * Magento does not record who wrote a comment. One that shows on the storefront can be the customer's;
     * Hyva Checkout marks what the customer wrote at the checkout, which does not have to show there.
     *
     * @param array<string, mixed> $row
     */
    private function mayBeWrittenByCustomer(array $row): bool
    {
        return !empty($row['is_visible_on_front']) || !empty($row['is_customer_comment']);
    }
}
