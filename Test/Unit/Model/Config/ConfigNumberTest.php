<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Model\Config;

use MagoAssistant\Mago\Model\Config\ConfigNumber;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ConfigNumberTest extends TestCase
{
    #[Test]
    public function aLimitFallsBackToItsDefaultUnlessItIsPositive(): void
    {
        self::assertSame(
            [25, 100, 100, 100, 100],
            array_map(static fn (mixed $value): int => ConfigNumber::positive($value, 100), ['25', '0', '-3', '', null])
        );
    }
}
