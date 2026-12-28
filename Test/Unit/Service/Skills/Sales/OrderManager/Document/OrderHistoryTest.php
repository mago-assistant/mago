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
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConfigRepository;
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
        $entry = $this->history([$row + ['comment' => 'Some text', 'status' => 'processing']], readable: true)[0];

        self::assertSame('Some text', $entry[$expectedField]);
        self::assertCount(3, $entry);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function comments(): array
    {
        return [
            'staff or a system' => [['is_visible_on_front' => '0'], 'staff_comment'],
            'staff, customer notified' => [
                ['is_visible_on_front' => '0', 'is_customer_notified' => '1'],
                'staff_comment',
            ],
            'not marked by Hyva Checkout' => [
                ['is_visible_on_front' => '0', 'is_customer_comment' => '0'],
                'staff_comment',
            ],
            'on the storefront' => [['is_visible_on_front' => '1'], 'customer_comment'],
            'marked by Hyva Checkout' => [
                ['is_visible_on_front' => '0', 'is_customer_comment' => '1'],
                'customer_comment',
            ],
        ];
    }

    #[Test]
    public function onlyAStaffCommentIsReadable(): void
    {
        $masked = [PiiClass::TOKENISE, 'customertext'];

        self::assertSame(
            ['comment' => $masked, 'staff_comment' => [PiiClass::PUBLIC], 'customer_comment' => $masked],
            OrderHistory::FIELD_CLASSIFICATION
        );
    }

    /**
     * Staff, payment modules and integrations put names, addresses and customer remarks in a comment as well
     *
     * @param array<string, mixed> $row
     */
    #[Test]
    #[DataProvider('comments')]
    public function aStaffCommentIsOnlyReadableOnceTheMerchantChoseThat(array $row, string $readableField): void
    {
        $row += ['comment' => 'Some text', 'status' => 'processing'];

        self::assertSame(
            $readableField === 'customer_comment' ? 'customer_comment' : 'comment',
            array_key_last($this->history([$row])[0])
        );
        self::assertSame($readableField, array_key_last($this->history([$row], readable: true)[0]));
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
    private function history(array $rows, bool $readable = false): array
    {
        $collection = $this->createStub(Collection::class);
        $collection->method('getIterator')->willReturn(
            new ArrayIterator(array_map(static fn (array $row): DataObject => new DataObject($row), $rows))
        );
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);

        return (new OrderHistory(
            $factory,
            new StoreTime($this->createStub(TimezoneInterface::class)),
            (new FakeConfigRepository())->withOrderCommentsReadable($readable)
        ))->ofOrder(1);
    }
}
