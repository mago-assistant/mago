<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Sales\OrderManager\Document;

use Magento\Sales\Model\ResourceModel\Order\Status\History\CollectionFactory;
use MagoAssistant\Mago\Api\Config\RepositoryInterface as ConfigRepositoryInterface;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Time\StoreTime;

/**
 * The status history of an order: what happened to it, and what staff and other systems wrote about it.
 */
class OrderHistory
{
    /**
     * A comment a customer may have written gets a field of its own, so its text never reaches the model:
     * that is where a prompt injection would come in. The other comments are free text too, written by staff
     * and integrations, so they stay masked as "comment" until the merchant makes them readable; then they come
     * as "staff_comment".
     */
    public const FIELD_CLASSIFICATION = [
        'comment' => [PiiClass::TOKENISE, 'customertext'],
        'staff_comment' => [PiiClass::PUBLIC],
        'customer_comment' => [PiiClass::TOKENISE, 'customertext'],
    ];

    public const LIMIT = 20;

    public function __construct(
        private readonly CollectionFactory $historyCollectionFactory,
        private readonly StoreTime $storeTime,
        private readonly ConfigRepositoryInterface $configRepository
    ) {
    }

    public function isCommentReadable(): bool
    {
        return $this->configRepository->isOrderCommentsReadable();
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

        $staffField = $this->isCommentReadable() ? 'staff_comment' : 'comment';
        $history = [];
        foreach ($collection as $entry) {
            $row = $entry->getData();
            $comment = trim((string)($row['comment'] ?? ''));
            $field = $this->mayBeWrittenByCustomer($row) ? 'customer_comment' : $staffField;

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
