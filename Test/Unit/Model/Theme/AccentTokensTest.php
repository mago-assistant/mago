<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Model\Theme;

use MagoAssistant\Mago\Model\Theme\AccentTokens;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class AccentTokensTest extends TestCase
{
    #[Test]
    public function itDerivesTheTokensFromTheDefaultAccent(): void
    {
        self::assertSame([
            '--mago-accent' => '#E65000',
            '--mago-accent-hover' => '#b84000',
            '--mago-accent-light' => '#fbe4d8',
            '--mago-accent-rgb' => '230,80,0',
            '--mago-accent-text' => '#FFFFFF',
        ], (new AccentTokens())->derive('#E65000', '#FFFFFF'));
    }

    #[Test]
    public function itLightensTheHoverColorOfADarkAccent(): void
    {
        $tokens = (new AccentTokens())->derive('#000000', '#FFFFFF');

        self::assertSame('#3f3f3f', $tokens['--mago-accent-hover']);
    }

    #[Test]
    public function itDarkensTheHoverColorOfALightAccent(): void
    {
        $tokens = (new AccentTokens())->derive('#FFFFFF', '#000000');

        self::assertSame('#cccccc', $tokens['--mago-accent-hover']);
        self::assertSame('#ffffff', $tokens['--mago-accent-light']);
    }
}
