<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Conversation;

use MagoAssistant\Mago\Service\Ai\ChatService;
use MagoAssistant\Mago\Service\Conversation\ReplayHistory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ReplayHistoryTest extends TestCase
{
    #[Test]
    public function aReadOfTheLastTurnsGoesBackWithItsResult(): void
    {
        $messages = [
            ['role' => 'user', 'content' => 'Disable 24-MB03'],
            $this->storedRead('read_1'),
            ['role' => 'tool', 'tool_call_id' => 'read_1', 'content' => '{}'],
            ['role' => 'assistant', 'content' => 'Which store views?'],
            ['role' => 'user', 'content' => 'Why did you want to do that?'],
        ];

        self::assertSame(['read_1' => true], (new ReplayHistory())->answeredCallIds($messages));
    }

    #[Test]
    public function anOlderReadIsLeftOutButAWriteResultStays(): void
    {
        $messages = array_merge(
            [
                ['role' => 'user', 'content' => 'Disable 24-MB03'],
                $this->storedRead('read_1'),
                ['role' => 'tool', 'tool_call_id' => 'read_1', 'content' => '{}'],
                ['role' => 'assistant', 'content' => '', 'tool_calls' => json_encode([['id' => 'write_1', 'name' => 'x']])],
                ['role' => 'tool', 'tool_call_id' => 'write_1', 'content' => '{}'],
            ],
            array_fill(0, ReplayHistory::READ_TURNS_KEPT + 1, ['role' => 'user', 'content' => 'And then?'])
        );

        self::assertSame(['write_1' => true], (new ReplayHistory())->answeredCallIds($messages));
    }

    #[Test]
    public function aPreviewFollowedByQuestionsStaysWithTheWriteThatUsedIt(): void
    {
        $messages = [
            ['role' => 'user', 'content' => 'Disable 24-MB03'],
            $this->storedRead('preview_1'),
            ['role' => 'tool', 'tool_call_id' => 'preview_1', 'content' => '{}'],
            ['role' => 'assistant', 'content' => 'Also in the Nederlands store view?'],
            ['role' => 'user', 'content' => 'Why did you want to do that?'],
            ['role' => 'assistant', 'content' => 'Because the preview showed it has its own value.'],
            ['role' => 'user', 'content' => 'Default scope only'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => json_encode([['id' => 'queue_1', 'name' => 'product_bulk_update']])],
            ['role' => 'tool', 'tool_call_id' => 'queue_1', 'content' => '{"rejected_by_admin":true}'],
            ['role' => 'user', 'content' => 'Why did you want to do that?'],
        ];

        self::assertSame(['preview_1' => true, 'queue_1' => true], (new ReplayHistory())->answeredCallIds($messages));
    }

    /**
     * @return array<string, mixed>
     */
    private function storedRead(string $id): array
    {
        return ['role' => 'assistant', 'content' => '', 'tool_calls' => json_encode([['id' => $id, 'name' => 'product_bulk_update', ChatService::STORED_READ => true]])];
    }
}
