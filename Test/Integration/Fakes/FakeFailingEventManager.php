<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Fakes;

use Magento\Framework\Event\ManagerInterface;
use RuntimeException;

/**
 * An event manager whose observers fail, like a full page cache backend that is down
 */
final class FakeFailingEventManager implements ManagerInterface
{
    /** @var list<string> */
    private array $dispatched = [];

    public function dispatch($eventName, array $data = []): void
    {
        $this->dispatched[] = (string)$eventName;

        throw new RuntimeException('Cache backend unavailable');
    }

    /**
     * @return list<string>
     */
    public function dispatchedEvents(): array
    {
        return $this->dispatched;
    }
}
