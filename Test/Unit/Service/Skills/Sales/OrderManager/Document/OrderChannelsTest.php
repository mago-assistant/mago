<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Sales\OrderManager\Document;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Sales\Model\ResourceModel\Order\Collection as OrderCollection;
use MagoAssistant\Mago\Service\Skills\Sales\OrderManager\Document\OrderChannels;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConfigRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class OrderChannelsTest extends TestCase
{
    #[Test]
    public function aChannelNameMatchesWhateverItsCase(): void
    {
        $orders = $this->createMock(OrderCollection::class);
        $orders->expects(self::once())->method('addFieldToFilter')->with('main_table.remote_ip', ['eq' => 'x']);

        $this->channels()->filter($orders, 'école');
    }

    #[Test]
    public function aPaymentMethodTheStoreDoesNotKnowCannotBeAChannel(): void
    {
        $this->expectExceptionMessage('This store has no payment method with code "punchout"');

        $this->channels()->condition(
            ['name' => 'OCI', 'source' => OrderChannels::BY_PAYMENT_METHOD, 'field' => '', 'value' => 'punchout']
        );
    }

    private function channels(): OrderChannels
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('describeTable')->willReturn(['remote_ip' => []]);
        $connection->method('fetchOne')->willReturn(false);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $payment = $this->createStub(PaymentHelper::class);
        $payment->method('getPaymentMethods')->willReturn(['it_punchout' => []]);

        return new OrderChannels(
            (new FakeConfigRepository())->withOrderChannels(
                [['name' => 'École', 'source' => OrderChannels::BY_ORDER_FIELD, 'field' => 'remote_ip', 'value' => 'x']]
            ),
            $resource,
            $payment
        );
    }
}
