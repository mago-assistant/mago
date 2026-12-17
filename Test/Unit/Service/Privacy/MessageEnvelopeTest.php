<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Privacy;

use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;
use MagoAssistant\Mago\Test\Unit\Fakes\PrivacyFixture;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A failure always reaches the model in Mago's words. An ordinary message needs a classification.
 */
final class MessageEnvelopeTest extends TestCase
{
    private function filter(): PrivacyFilter
    {
        return PrivacyFixture::filter();
    }

    #[Test]
    public function aKnownFailureNeedsNoFieldDeclarationAndCannotSupplyItsOwnMessage(): void
    {
        $result = $this->filter()->filter([], [
            'error_code' => 'missing_store_view',
            'error' => 'Unknown store view: private-store',
        ]);

        self::assertSame(['error' => 'Choose a store view.', 'error_code' => 'missing_store_view'], $result);
    }

    #[Test]
    public function aMessageNoToolDeclaresIsStripped(): void
    {
        $result = $this->filter()->filter(
            ['success' => [PiiClass::PUBLIC]],
            ['success' => true, 'message' => 'Order 000000549 belongs to Jan Jansen']
        );

        self::assertSame(['success' => true], $result);
    }

    #[Test]
    public function aDeclaredMessageCrossesLikeAnyOtherField(): void
    {
        $result = $this->filter()->filter(
            ['message' => [PiiClass::PUBLIC]],
            ['message' => 'Cache type "config" has been flushed']
        );

        self::assertSame('Cache type "config" has been flushed', $result['message']);
    }

    #[Test]
    public function aNameInAMissMessageNoLongerReachesTheModel(): void
    {
        $classes = (new \ReflectionClass(
            \MagoAssistant\Mago\Service\Skills\Analytics\CustomerData\LookupCustomerAction::class
        ))->newInstanceWithoutConstructor()->getFieldClassification();

        $result = $this->filter()->filter($classes, [
            'results' => [],
            'message' => 'No customers found matching "Jan Jansen"',
        ]);

        self::assertStringNotContainsString('Jan Jansen', (string)json_encode($result));
    }
}
