<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Ai;

use MagoAssistant\Mago\Service\Ai\HistoryFormatter;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement\ShownFormHistory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HistoryFormatterTest extends TestCase
{
    #[Test]
    public function aCallWithAllItsResultsGoesAlongWithThem(): void
    {
        $formatted = (new HistoryFormatter())->format([
            ['role' => 'user', 'content' => 'hi'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => json_encode([$this->call('t1')])],
            ['role' => 'tool', 'tool_call_id' => 't1', 'content' => '{}'],
        ]);

        self::assertSame(['user', 'assistant', 'tool'], array_column($formatted, 'role'));
        self::assertSame('t1', $formatted[1]['tool_calls'][0]['id']);
        self::assertSame('t1', $formatted[2]['tool_call_id']);
    }

    #[Test]
    public function aCallWithoutAResultIsDroppedAndTheTextOfItsMessageKept(): void
    {
        $formatted = (new HistoryFormatter())->format([
            ['role' => 'assistant', 'content' => 'asking', 'tool_calls' => [$this->call('t1')]],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [$this->call('t2')]],
        ]);

        self::assertCount(1, $formatted);
        self::assertArrayNotHasKey('tool_calls', $formatted[0]);
    }

    #[Test]
    public function aToolRowWhoseCallIsNotInTheHistoryStillKeepsItsOwnIdPairing(): void
    {
        $formatted = (new HistoryFormatter())->format([
            ['role' => 'user', 'content' => 'hi'],
            ['role' => 'tool', 'tool_call_id' => 't9', 'content' => '{}'],
        ]);

        self::assertSame('t9', $formatted[1]['tool_call_id']);
    }

    #[Test]
    public function aCallIdOfZeroPairsLikeAnyOther(): void
    {
        $formatted = (new HistoryFormatter())->format([
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [$this->call('0')]],
            ['role' => 'tool', 'tool_call_id' => '0', 'content' => '{}'],
        ]);

        self::assertSame('0', $formatted[0]['tool_calls'][0]['id']);
        self::assertSame('0', $formatted[1]['tool_call_id']);
    }

    #[Test]
    public function aReadAndAFormInOneTurnLeaveNoToolRowWithoutItsCall(): void
    {
        $read = $this->call('t0');
        $form = $this->call('t1') + ['ask_fields' => ['price']];
        $stored = [
            ['role' => 'user', 'content' => 'create a mug'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => json_encode([$read, $form])],
            ['role' => 'user', 'content' => 'price 5'],
        ];

        $formatted = (new HistoryFormatter())->format((new ShownFormHistory())->restore($stored));

        $callIds = [];
        foreach ($formatted as $message) {
            foreach ($message['tool_calls'] ?? [] as $call) {
                $callIds[] = $call['id'];
            }
        }
        foreach ($formatted as $message) {
            if ($message['role'] === 'tool') {
                self::assertContains($message['tool_call_id'], $callIds);
            }
        }
        self::assertSame(['t1'], $callIds);
    }

    #[Test]
    public function aFormCallWithIdZeroSurvivesTheRestoreAndFormat(): void
    {
        $form = $this->call('0') + ['ask_fields' => ['price']];
        $stored = [
            ['role' => 'user', 'content' => 'create a mug'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [$form]],
            ['role' => 'user', 'content' => 'price 5'],
        ];

        $formatted = (new HistoryFormatter())->format((new ShownFormHistory())->restore($stored));

        self::assertSame(['user', 'assistant', 'tool', 'user'], array_column($formatted, 'role'));
        self::assertSame('0', $formatted[2]['tool_call_id']);
    }

    /**
     * @return array<string, mixed>
     */
    private function call(string $id): array
    {
        return [
            'id' => $id,
            'name' => 'product_management',
            'input' => ['action' => 'create_product', 'sku' => 'ABC-1'],
        ];
    }
}
