<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Error\ToolFailureFormatter;
use MagoAssistant\Mago\Service\Privacy\ConversationVault;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;

/** The production privacy path with an in-memory error log. */
final class PrivacyFixture
{
    public static function failures(?FakeLogger $log = null): ToolFailureFormatter
    {
        $logger = new ErrorLogger($log ?? new FakeLogger(), new Json());

        return new ToolFailureFormatter(new ErrorReporter($logger, new PiiHeuristic()), new FakeEncryptor());
    }

    public static function filter(?ConversationVault $vault = null, ?FakeLogger $log = null): PrivacyFilter
    {
        return new PrivacyFilter($vault ?? new ConversationVault(), new PiiHeuristic(), self::failures($log));
    }

    public static function service(ConversationVault $vault, ?FakeLogger $log = null): PrivacyService
    {
        return new PrivacyService(self::filter($vault, $log), $vault, new PiiHeuristic());
    }
}
