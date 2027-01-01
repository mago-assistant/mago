<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Store\CurrencyRates;

use Magento\Framework\HTTP\AsyncClientInterface;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Skills\Store\CurrencyRates\EcbRates;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EcbRatesTest extends TestCase
{
    public const FEED = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<gesmes:Envelope xmlns:gesmes="http://www.gesmes.org/xml/2002-08-01"
    xmlns="http://www.ecb.int/vocabulary/2002-08-01/eurofxref">
    <gesmes:subject>Reference rates</gesmes:subject>
    <Cube>
        <Cube time="2026-12-24">
            <Cube currency="USD" rate="1.0800"/>
            <Cube currency="GBP" rate="0.8400"/>
            <Cube currency="JPY" rate="162.50"/>
        </Cube>
    </Cube>
</gesmes:Envelope>
XML;

    #[Test]
    public function itReadsTheRatesOfOneEuroAndTheirDay(): void
    {
        self::assertSame(
            ['date' => '2026-12-24', 'rates' => ['EUR' => 1.0, 'USD' => 1.08, 'GBP' => 0.84, 'JPY' => 162.5]],
            $this->ecbRates()->parse(self::FEED)
        );
    }

    #[Test]
    public function aFeedWithoutRatesOrThatIsNoXmlGivesNothing(): void
    {
        self::assertNull($this->ecbRates()->parse('<html>Maintenance</html>'));
        self::assertNull($this->ecbRates()->parse('not xml'));
        self::assertNull($this->ecbRates()->parse(str_replace('2026-12-24', 'today', self::FEED)));
    }

    private function ecbRates(): EcbRates
    {
        return new EcbRates($this->createMock(AsyncClientInterface::class), $this->createMock(ErrorReporter::class));
    }
}
