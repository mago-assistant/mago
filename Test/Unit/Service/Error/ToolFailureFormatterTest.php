<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Error;

use MagoAssistant\Mago\Service\Error\ToolFailureFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ToolFailureFormatterTest extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function calls(): array
    {
        return [
            'an action' => [['action' => 'delete_options'], 'layered_navigation delete_options'],
            'a tool without actions' => [[], 'layered_navigation'],
            'text the model put there' => [['action' => 'delete for jan@example.test'], 'layered_navigation'],
            'not a text' => [['action' => ['delete_options']], 'layered_navigation'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[Test]
    #[DataProvider('calls')]
    public function theLogNamesTheActionOnlyWhenItCanBeOne(array $input, string $expected): void
    {
        self::assertSame($expected, ToolFailureFormatter::sourceOf('layered_navigation', $input));
    }
}
