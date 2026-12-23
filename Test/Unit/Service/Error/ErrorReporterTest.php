<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Error;

use MageOS\AiBase\Exceptions\AiAuthenticationException;
use MageOS\AiBase\Exceptions\AiContentFilteredException;
use MageOS\AiBase\Exceptions\AiInvalidRequestException;
use MageOS\AiBase\Exceptions\AiRateLimitedException;
use MageOS\AiBase\Exceptions\AiServiceException;
use MageOS\AiBase\Exceptions\AiToolCallException;
use MageOS\AiBase\Exceptions\AiTransientException;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Phrase;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Api\Conversation\ConversationNotWritableException;
use MagoAssistant\Mago\Model\Conversation\ConversationNotFoundException;
use MagoAssistant\Mago\Service\Ai\AiNotConfiguredException;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ErrorReporterTest extends TestCase
{
    private FakeLogger $logger;

    private ErrorReporter $reporter;

    protected function setUp(): void
    {
        $this->logger = new FakeLogger();
        $this->reporter = new ErrorReporter(new ErrorLogger($this->logger, new Json()), new PiiHeuristic());
    }

    /**
     * A provider or driver puts the endpoint, its key and the data it choked on in the message
     */
    #[Test]
    public function anUnexpectedExceptionReachesTheCallerOnlyAsAReference(): void
    {
        $exception = new \RuntimeException(
            'HTTP 500 from https://api.example.test/v1/chat?key=sk-live-123: duplicate entry jan@example.test'
        );

        $message = $this->reporter->report('ChatService', $exception);

        self::assertStringNotContainsString('example.test', $message);
        self::assertStringNotContainsString('sk-live-123', $message);
        self::assertMatchesRegularExpression('/Reference: ([0-9a-f]{8})/', $message);
        preg_match('/Reference: ([0-9a-f]{8})/', $message, $match);

        $logged = implode("\n", $this->logger->getMessages());
        self::assertStringContainsString('ChatService: [' . $match[1] . '] RuntimeException: HTTP 500', $logged);
        self::assertStringNotContainsString('jan@example.test', $logged, 'personal data is masked in the log');
        self::assertStringContainsString(__FILE__, $logged);
        self::assertStringNotContainsString('sk-live-123', $logged, 'credentials are redacted in the log');
        self::assertStringContainsString('key=[redacted]', $logged);
    }

    #[Test]
    public function theLogNamesTheCauseAWrappedExceptionCarries(): void
    {
        $cause = new \RuntimeException('cURL error 6: Could not resolve host; Authorization: Bearer abc.def-123');

        $this->reporter->report('ChatService', new \LogicException('Request failed', 0, $cause));

        $logged = implode("\n", $this->logger->getMessages());
        self::assertStringContainsString('caused by RuntimeException: cURL error 6', $logged);
        self::assertStringNotContainsString('abc.def-123', $logged);
        self::assertStringContainsString('Authorization: [redacted]', $logged);
    }

    /**
     * @return array<string, array{0: \Throwable}>
     */
    public static function messagesWrittenForTheAdmin(): array
    {
        return [
            'no AI service configured' => [new AiNotConfiguredException(__('No AI service configured.'))],
            'not an admin token' => [new AuthorizationException(__('This endpoint requires an admin user token.'))],
            'conversation not found' => [new ConversationNotFoundException('Conversation not found: 12')],
            'conversation not writable' => [new ConversationNotWritableException('This chat is archived.')],
            'no such entity' => [new NoSuchEntityException(__('No such entity.'))],
        ];
    }

    #[Test]
    #[DataProvider('messagesWrittenForTheAdmin')]
    public function aMessageWrittenForTheAdminPassesAsWritten(\Throwable $exception): void
    {
        self::assertSame($exception->getMessage(), $this->reporter->report('ChatManagement', $exception));
        self::assertSame([], $this->logger->getMessages());
    }

    /**
     * @return array<string, array{0: AiServiceException, 1: string}>
     */
    public static function providerFailuresByType(): array
    {
        return [
            'rejected key' => [
                new AiAuthenticationException(self::providerText()),
                'The AI provider rejected the API key. Check the key under '
                    . 'Stores > Configuration > Mage-OS > AI Configuration.',
            ],
            'rate limit' => [
                new AiRateLimitedException(self::providerText(), 30),
                'The AI provider is rate limiting this account. Wait a moment and try again.',
            ],
            'server error or no connection' => [
                new AiTransientException(self::providerText()),
                'The AI provider could not be reached or returned a server error. Try again.',
            ],
            'content filter' => [
                new AiContentFilteredException(self::providerText()),
                'The AI provider\'s content filter blocked this request. Rephrase it and try again.',
            ],
            'rejected request' => [
                new AiInvalidRequestException(self::providerText()),
                'The AI provider rejected the request. Check the model configured for this service, '
                    . 'or start a new conversation if this one is long.',
            ],
        ];
    }

    /**
     * The type says what the admin can do; the text is the provider's and only the log gets it (#382)
     */
    #[Test]
    #[DataProvider('providerFailuresByType')]
    public function aProviderFailureIsReportedByWhatItsTypeSays(AiServiceException $exception, string $sentence): void
    {
        $message = $this->reporter->report('Stream Controller', $exception);

        self::assertMatchesRegularExpression('/ Reference: ([0-9a-f]{8})$/', $message);
        preg_match('/ Reference: ([0-9a-f]{8})$/', $message, $match);
        self::assertSame($sentence . $match[0], $message, 'nothing of the provider\'s text reaches the chat');

        $logged = implode("\n", $this->logger->getMessages());
        self::assertStringContainsString(
            'Stream Controller: [' . $match[1] . '] ' . $exception::class . ': AI request to service "anthropic"',
            $logged
        );
        self::assertStringContainsString('invalid x-api-key', $logged);
        self::assertStringNotContainsString('sk-ant-live-123', $logged, 'credentials are redacted in the log');
    }

    /**
     * @return array<string, array{0: AiServiceException}>
     */
    public static function providerFailuresWithoutARemedy(): array
    {
        return [
            'not one of the typed failures' => [new AiServiceException(self::providerText())],
            'malformed tool call' => [new AiToolCallException(self::providerText())],
        ];
    }

    /**
     * A LocalizedException like Magento's own, but the text is the provider's and the type names no fix
     */
    #[Test]
    #[DataProvider('providerFailuresWithoutARemedy')]
    public function aProviderFailureWithoutARemedyIsReportedOnlyAsAReference(AiServiceException $exception): void
    {
        $message = $this->reporter->report('Stream Controller', $exception);

        self::assertMatchesRegularExpression(
            '/^Something went wrong while handling this request\. Reference: [0-9a-f]{8} /',
            $message
        );
        self::assertStringNotContainsString('anthropic', $message);
        self::assertStringNotContainsString('example.test', $message);
        self::assertStringNotContainsString('sk-ant-live-123', $message);
        self::assertStringNotContainsString('invalid x-api-key', $message);
    }

    /**
     * "Failed to create page: <what the REST client reported>" is one failure, so support needs one search
     */
    #[Test]
    public function aWrappedFailureKeepsTheReferenceItIsAlreadyLoggedUnder(): void
    {
        $inner = $this->reporter->reportRouteFailure(new \RuntimeException('SQLSTATE[23000]'));

        $reference = $this->reporter->logMessage('Tool Error', 'Failed to create page: ' . $inner);

        self::assertStringEndsWith($reference, $inner);
        $log = $this->logger->getMessages();
        self::assertCount(2, $log);
        self::assertStringContainsString('[' . $reference . ']', $log[0]);
        self::assertStringContainsString('[' . $reference . '] Failed to create page', $log[1]);
    }

    /**
     * The entry with the class, file and cause has to turn up under the reference the merchant gets
     */
    #[Test]
    public function magentosOwnReasonKeepsTheReferenceItsExceptionIsLoggedUnder(): void
    {
        $reason = $this->reporter->reportToolFailure('url_rewrite_manager create', new AlreadyExistsException(
            __('URL key for specified store already exists.')
        ));

        $reference = $this->reporter->logMessage('Tool Error', 'Failed to create URL rewrite: ' . $reason);

        $log = $this->logger->getMessages();
        self::assertCount(2, $log);
        self::assertStringContainsString('[' . $reference . '] ' . AlreadyExistsException::class, $log[0]);
        self::assertStringContainsString('[' . $reference . '] Failed to create URL rewrite', $log[1]);
    }

    #[Test]
    public function aReferenceFromSomewhereElseIsNotReused(): void
    {
        self::assertNotSame('deadbeef', $this->reporter->logMessage('Tool Error', 'Failed. Reference: deadbeef'));
    }

    /**
     * Magento's own validation tells the model what to change; a driver exception carries the query
     */
    #[Test]
    public function aFailedToolCallKeepsMagentosReasonButNotTheQuery(): void
    {
        $validation = new AlreadyExistsException(__('URL key for specified store already exists.'));
        $driver = new \RuntimeException("SQLSTATE[23000]: Duplicate entry 'jan@example.test' for key 'email'");

        self::assertStringStartsWith(
            $validation->getMessage() . ' Reference: ',
            $this->reporter->reportToolFailure('Tool Error', $validation)
        );

        $message = $this->reporter->reportToolFailure('Tool Error url_rewrite_manager', $driver);
        self::assertStringNotContainsString('SQLSTATE', $message);
        self::assertStringContainsString('Reference:', $message);
        self::assertStringContainsString('SQLSTATE[23000]', implode("\n", $this->logger->getMessages()));
    }

    /**
     * Core repositories put the driver's text in their own message ("Could not save the page: %1")
     */
    #[Test]
    public function aMagentoMessageWrappingADriverErrorIsTreatedAsTheDriverError(): void
    {
        $driver = new \RuntimeException("SQLSTATE[23000]: Duplicate entry, query was: INSERT INTO cms_page");
        $wrapped = new LocalizedException(__('Could not save the page: %1', $driver->getMessage()), $driver);

        $message = $this->reporter->reportToolFailure('Tool Error cms_page', $wrapped);

        self::assertStringNotContainsString('INSERT INTO', $message);
        self::assertStringContainsString('Reference:', $message);
    }

    /**
     * An HTTP client can also quote the request headers it sent (#225)
     */
    #[Test]
    public function theLogRedactsCredentialsInHeaderForm(): void
    {
        $this->reporter->log('AddonFeed', new \RuntimeException(
            'Request failed. Headers: x-api-key: abc123; Authorization: Basic dXNlcjpwYXNz, Accept: json'
        ));

        $logged = implode("\n", $this->logger->getMessages());
        self::assertStringNotContainsString('abc123', $logged);
        self::assertStringNotContainsString('dXNlcjpwYXNz', $logged);
        self::assertStringContainsString('x-api-key: [redacted]', $logged);
        self::assertStringContainsString('Accept: json', $logged);
    }

    #[Test]
    public function theLogRedactsJsonQuotedHeadersButNotProse(): void
    {
        $this->reporter->log('AddonFeed', new \RuntimeException(
            '{"x-api-key":"abc123def","api_key": "zyx987wvu"} {"x-api-key": ["qrs456tuv"]} '
            . "'Authorization': 'Basic mno321pqr' Missing authorization: see the docs"
        ));

        $logged = implode("\n", $this->logger->getMessages());
        self::assertStringNotContainsString('abc123def', $logged);
        self::assertStringNotContainsString('zyx987wvu', $logged);
        self::assertStringNotContainsString('qrs456tuv', $logged);
        self::assertStringNotContainsString('mno321pqr', $logged);
        self::assertStringContainsString('Missing authorization: see the docs', $logged);
    }

    /**
     * Mago's own "No store view is available." quotes nothing and still reaches the admin (#225)
     */
    #[Test]
    public function aNoSuchEntityWithoutParametersPassesAsWritten(): void
    {
        $exception = new NoSuchEntityException(__('No store view is available.'));

        self::assertSame('No store view is available.', $this->reporter->report('ChatManagement', $exception));
    }

    /**
     * Core puts the value it looked up in "No such entity with %fieldName = %fieldValue" (#225)
     */
    #[Test]
    public function aNoSuchEntityThatQuotesTheValueItLookedUpIsReportedByReference(): void
    {
        $exception = NoSuchEntityException::singleField('email', 'jan@example.test');

        $message = $this->reporter->report('ChatManagement', $exception);

        self::assertStringNotContainsString('jan@example.test', $message);
        self::assertStringContainsString('Reference:', $message);
    }

    /**
     * What MageOS_AiBase puts in a typed failure: the service code and the provider's own text
     */
    private static function providerText(): Phrase
    {
        return __(
            'AI request to service "%1" failed: %2',
            'anthropic',
            'HTTP 401 from https://api.example.test/v1/messages: invalid x-api-key sk-ant-live-123'
        );
    }
}
