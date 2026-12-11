<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Catalog\ProductManagement;

use MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement\FormAlreadyShown;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement\ShownFormHistory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ShownFormHistoryTest extends TestCase
{
    #[Test]
    public function aStoredFormGetsItsToolResultBackRightAfterTheCall(): void
    {
        $restored = (new ShownFormHistory())->restore($this->stored(json_encode($this->call())));

        self::assertSame('tool', $restored[2]['role']);
        self::assertSame('t1', $restored[2]['tool_call_id']);
        self::assertSame(['price', 'qty'], json_decode($restored[2]['content'], true)['ask_fields']);
        self::assertSame('user', $restored[3]['role']);
    }

    #[Test]
    public function theRestoredHistoryIsWhatTheSkuScanNeeds(): void
    {
        $restored = (new ShownFormHistory())->restore($this->stored($this->call()));

        self::assertTrue((new FormAlreadyShown())->forSku($restored, 'ABC-1', 3));
    }

    #[Test]
    public function aCallThatAlreadyHasItsResultOrNoFormIsLeftAlone(): void
    {
        $withResult = $this->stored($this->call());
        array_splice($withResult, 2, 0, [['role' => 'tool', 'tool_call_id' => 't1', 'content' => '{}']]);
        $call = $this->call();
        unset($call[0]['ask_fields']);

        self::assertCount(4, (new ShownFormHistory())->restore($withResult));
        self::assertCount(3, (new ShownFormHistory())->restore($this->stored($call)));
    }

    #[Test]
    public function aSiblingCallWithoutAResultIsLeftOutSoNoToolRowIsLeftWithoutItsCall(): void
    {
        $read = ['id' => 't0', 'name' => 'product_management', 'input' => ['action' => 'list_categories']];
        $restored = (new ShownFormHistory())->restore($this->stored([$read, $this->call()[0]]));

        self::assertSame(['t1'], array_column($restored[1]['tool_calls'], 'id'));
        self::assertSame('t1', $restored[2]['tool_call_id']);
    }

    #[Test]
    public function aSiblingThatHasItsResultStaysWithItsCall(): void
    {
        $read = ['id' => 't0', 'name' => 'product_management', 'input' => ['action' => 'list_categories']];
        $messages = $this->stored([$read, $this->call()[0]]);
        array_splice($messages, 2, 0, [['role' => 'tool', 'tool_call_id' => 't0', 'content' => '{}']]);

        $restored = (new ShownFormHistory())->restore($messages);

        self::assertSame(['t0', 't1'], array_column($restored[1]['tool_calls'], 'id'));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function call(): array
    {
        return [[
            'id' => 't1',
            'name' => 'product_management',
            'input' => ['action' => 'create_product', 'sku' => 'ABC-1'],
            'ask_fields' => ['price', 'qty'],
        ]];
    }

    /**
     * @param array<int, array<string, mixed>>|string $toolCalls
     * @return array<int, array<string, mixed>>
     */
    private function stored(array|string $toolCalls): array
    {
        return [
            ['role' => 'user', 'content' => 'create a mug'],
            ['role' => 'assistant', 'content' => 'Fill this in', 'tool_calls' => $toolCalls],
            ['role' => 'user', 'content' => 'price 5'],
        ];
    }
}
