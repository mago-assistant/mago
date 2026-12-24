<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Model\Config\Backend;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\Exception\ValidatorException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Model\Config\Backend\OrderChannels;
use MagoAssistant\Mago\Service\Skills\Sales\OrderManager\Document\OrderChannels as OrderChannelsService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class OrderChannelsTest extends TestCase
{
    private const B2B = ['name' => 'B2B', 'source' => 'customer_group', 'field' => '', 'value' => 'Wholesale'];

    #[Test]
    public function aSavedChannelThatNoLongerMatchesDoesNotBlockSavingTheSection(): void
    {
        $backend = $this->backend(saved: ['row1' => self::B2B]);
        $backend->setData('value', ['row1' => self::B2B]);

        $backend->beforeSave();

        self::assertSame(json_encode(['row1' => self::B2B]), $backend->getData('value'));
    }

    #[Test]
    public function aNewOrChangedChannelThatCannotMatchIsRefused(): void
    {
        $backend = $this->backend(saved: ['row1' => self::B2B]);
        $backend->setData('value', ['row1' => ['value' => 'Wholesale NL'] + self::B2B]);

        $this->expectException(ValidatorException::class);
        $backend->beforeSave();
    }

    /**
     * @param array<string, array<string, string>> $saved
     */
    private function backend(array $saved): OrderChannels
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn(json_encode($saved));
        $service = $this->createStub(OrderChannelsService::class);
        $service->method('condition')->willThrowException(new \InvalidArgumentException('No such group'));

        $context = $this->createStub(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createStub(EventManager::class));

        return new OrderChannels(
            $context,
            $this->createStub(Registry::class),
            $config,
            $this->createStub(TypeListInterface::class),
            $service,
            serializer: new Json()
        );
    }
}
