<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use Magento\Framework\Event\ManagerInterface;

/**
 * Records dispatched event names instead of running observers.
 */
final class FakeEventManager implements ManagerInterface
{
    /** @var string[] */
    private array $dispatched = [];

    /** @var list<array{name: string, data: array<string, mixed>}> */
    private array $events = [];

    public function dispatch($eventName, array $data = []): void
    {
        $this->dispatched[] = (string)$eventName;
        $this->events[] = ['name' => (string)$eventName, 'data' => $data];
    }

    /**
     * @return list<array<string, mixed>> The data of every dispatch of this event, in order
     */
    public function dataOf(string $eventName): array
    {
        return array_values(array_map(
            static fn (array $event): array => $event['data'],
            array_filter($this->events, static fn (array $event): bool => $event['name'] === $eventName)
        ));
    }

    /**
     * @return string[]
     */
    public function dispatchedEvents(): array
    {
        return $this->dispatched;
    }
}
