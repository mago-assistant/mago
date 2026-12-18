<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Sales\OrderManager\Document;

use ArrayIterator;
use Magento\Framework\DataObject;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Sales\Model\ResourceModel\Order\Status\History\Collection;
use Magento\Sales\Model\ResourceModel\Order\Status\History\CollectionFactory;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Skills\Sales\OrderManager\Document\OrderHistory;
use MagoAssistant\Mago\Service\Time\StoreTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class OrderHistoryTest extends TestCase
{
    /**
     * A customer's own words must not reach the model as readable text: that is how a prompt injection gets in.
     *
     * @param array<string, mixed> $row
     */
    #[Test]
    #[DataProvider('comments')]
    public function itKeepsWhatACustomerMayHaveWrittenApart(array $row, string $expectedField): void
    {
        $entry = $this->history([$row + ['comment' => 'Some text', 'status' => 'processing']])[0];

        self::assertSame('Some text', $entry[$expectedField]);
        self::assertCount(3, $entry);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function comments(): array
    {
        return [
            'staff or a system' => [['is_visible_on_front' => '0'], 'comment'],
            'staff, customer notified' => [['is_visible_on_front' => '0', 'is_customer_notified' => '1'], 'comment'],
            'not marked by Hyva Checkout' => [['is_visible_on_front' => '0', 'is_customer_comment' => '0'], 'comment'],
            'on the storefront' => [['is_visible_on_front' => '1'], 'customer_comment'],
            'marked by Hyva Checkout' => [
                ['is_visible_on_front' => '0', 'is_customer_comment' => '1'],
                'customer_comment',
            ],
        ];
    }

    #[Test]
    public function onlyStaffAndSystemCommentsAreReadable(): void
    {
        self::assertSame([PiiClass::PUBLIC], OrderHistory::FIELD_CLASSIFICATION['comment']);
        self::assertSame(
            [PiiClass::TOKENISE, 'customertext'],
            OrderHistory::FIELD_CLASSIFICATION['customer_comment']
        );
    }

    #[Test]
    public function aStatusChangeWithoutACommentStaysInTheHistory(): void
    {
        self::assertSame(
            [['date' => '', 'status' => 'complete']],
            $this->history([['status' => 'complete', 'comment' => null]])
        );
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return list<array<string, string>>
     */
    private function history(array $rows): array
    {
        $collection = $this->createStub(Collection::class);
        $collection->method('getIterator')->willReturn(
            new ArrayIterator(array_map(static fn (array $row): DataObject => new DataObject($row), $rows))
        );
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);

        return (new OrderHistory($factory, new StoreTime($this->createStub(TimezoneInterface::class))))->ofOrder(1);
    }
}
