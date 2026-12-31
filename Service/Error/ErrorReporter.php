<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Error;

use MageOS\AiBase\Exceptions\AiAuthenticationException;
use MageOS\AiBase\Exceptions\AiContentFilteredException;
use MageOS\AiBase\Exceptions\AiInvalidRequestException;
use MageOS\AiBase\Exceptions\AiRateLimitedException;
use MageOS\AiBase\Exceptions\AiTransientException;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Phrase;
use MagoAssistant\Mago\Api\Conversation\ConversationNotWritableException;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Model\Conversation\ConfirmationUnavailableException;
use MagoAssistant\Mago\Model\Conversation\ConversationNotFoundException;
use MagoAssistant\Mago\Service\Ai\AiNotConfiguredException;
use MagoAssistant\Mago\Service\Media\ImageAttachmentException;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;

/**
 * Turns a caught exception into what the admin or API caller may see, and logs the real one.
 *
 * An exception message is not written for the person reading the chat: a provider or HTTP client
 * puts the request URL, the status and the response body in it, a database driver the failing
 * query and its values (#202). So the caller gets a fixed sentence with a reference, and the log
 * gets the message under the same reference, with personal data masked the way chat text is.
 * Only exceptions this module raises with a message meant for the admin pass through as written.
 * A failure MageOS_AiBase typed is told apart by that type alone: its sentence says what the admin
 * can do about it, and the provider's text still only reaches the log (#382).
 */
class ErrorReporter
{
    /**
     * Credentials an HTTP client puts in a message: a key in the query string, a bearer header, a
     * provider key. The personal-data mask does not know them, and a log file is copied around.
     */
    private const SECRETS = [
        '/\b((?:x-)?api[_-]?key|authorization|proxy-authorization)["\']?\s*:\s*\[?\s*["\']?'
            . '(?:(?:basic|bearer|digest|token)\s+)?[A-Za-z0-9._~+\/=-]{6,}/i' => '$1: [redacted]',
        '/\b((?:api[_-]?)?key|token|secret|password|access_token)=[^&\s"\']+/i' => '$1=[redacted]',
        '/\bBearer\s+[A-Za-z0-9._~+\/=-]+/' => 'Bearer [redacted]',
        '/\bsk-[A-Za-z0-9_-]{8,}/' => '[redacted]',
    ];

    /**
     * Exceptions whose message is written for the person who made the request
     */
    private const USER_FACING = [
        AiNotConfiguredException::class,
        AuthorizationException::class,
        ConfirmationUnavailableException::class,
        ConversationNotFoundException::class,
        ConversationNotWritableException::class,
        ImageAttachmentException::class,
    ];

    /** @var array<string,true> References issued in this request */
    private array $issued = [];

    public function __construct(
        private readonly ErrorLogger $errorLogger,
        private readonly PiiHeuristic $piiHeuristic
    ) {
    }

    /**
     * Log the exception and return the message for the admin or API caller
     */
    public function report(string $context, \Throwable $exception): string
    {
        foreach (self::USER_FACING as $class) {
            if ($exception instanceof $class) {
                return $exception->getMessage();
            }
        }
        // Core fills "No such entity with %fieldName = %fieldValue" with the value it looked up;
        // a phrase without parameters ("No store view is available.") carries none.
        if ($exception instanceof NoSuchEntityException && $exception->getParameters() === []) {
            return $exception->getMessage();
        }

        return (string)$this->sentenceFor($exception, $this->log($context, $exception));
    }

    /**
     * The fixed sentence for an exception whose own message stays in the log
     *
     * What a provider answered with is its own text, but MageOS_AiBase types the failure, and the
     * type is enough to say whether the key, the model or only another try is what it takes. Without
     * it the fix for a revoked key sits in a log file the admin may have no access to (#382).
     *
     * @param \Throwable $exception
     * @param string $reference
     * @return Phrase
     */
    private function sentenceFor(\Throwable $exception, string $reference): Phrase
    {
        return match (true) {
            $exception instanceof AiAuthenticationException => __(
                'The AI provider rejected the API key. Check the key under '
                . 'Stores > Configuration > Mage-OS > AI Configuration. Reference: %1',
                $reference
            ),
            $exception instanceof AiRateLimitedException => __(
                'The AI provider is rate limiting this account. Wait a moment and try again. Reference: %1',
                $reference
            ),
            $exception instanceof AiTransientException => __(
                'The AI provider could not be reached or returned a server error. Try again. Reference: %1',
                $reference
            ),
            // Ahead of the type it extends: the filter refused what was asked, whichever model is set
            $exception instanceof AiContentFilteredException => __(
                'The AI provider\'s content filter blocked this request. Rephrase it and try again. Reference: %1',
                $reference
            ),
            // MageOS_AiBase also types a conversation over the model's context window this way
            $exception instanceof AiInvalidRequestException => __(
                'The AI provider rejected the request. Check the model configured for this service, '
                . 'or start a new conversation if this one is long. Reference: %1',
                $reference
            ),
            default => __(
                'Something went wrong while handling this request. Reference: %1 (see var/log/mago-error.log).',
                $reference
            ),
        };
    }

    /**
     * A diagnostic for a skill handling its own exception. A repository can wrap a database
     * or client failure in a LocalizedException, so check the whole chain. ToolFailureFormatter
     * replaces the diagnostic before the failure reaches the provider or conversation history, and
     * finds the reference in it, so the merchant gets the one the exception is logged under.
     */
    public function reportToolFailure(string $context, \Throwable $exception): string
    {
        $reference = $this->log($context, $exception);

        return $this->isMagentoReason($exception)
            ? $exception->getMessage() . ' Reference: ' . $reference
            : (string)__('The tool failed unexpectedly. Reference: %1 (see var/log/mago-error.log).', $reference);
    }

    public function reportRouteFailure(\Throwable $exception): string
    {
        $reference = $this->log('Internal API', $exception);

        return 'The store could not complete the request. Reference: ' . $reference;
    }

    /**
     * Log the exception with personal data masked, and return the reference it is logged under
     */
    public function log(string $context, \Throwable $exception): string
    {
        $entry = $this->describe($exception);
        // The cause an HTTP client or driver wraps is where the actual failure is named
        for ($previous = $exception->getPrevious(); $previous !== null; $previous = $previous->getPrevious()) {
            $entry .= ' | caused by ' . $this->describe($previous);
        }
        return $this->write($context, $entry);
    }

    /**
     * A tool can return a diagnostic instead of throwing. Apply the same masking and reference.
     *
     * @param string $context
     * @param string $message
     * @param string|null $reference To log it under; by default the one in the message, or a new one
     */
    public function logMessage(string $context, string $message, ?string $reference = null): string
    {
        return $this->write($context, $this->mask($message), $reference ?? $this->issuedReferenceIn($message));
    }

    /**
     * A tool often wraps a failure that is already logged ("Failed to create page: ... Reference: x").
     * Keep that reference, so support finds the cause and the wrapper in one search.
     */
    private function issuedReferenceIn(string $message): ?string
    {
        preg_match_all('/\b[a-f0-9]{8}\b/', $message, $matches);
        foreach ($matches[0] as $candidate) {
            if (isset($this->issued[$candidate])) {
                return $candidate;
            }
        }

        return null;
    }

    private function write(string $context, string $entry, ?string $reference = null): string
    {
        $reference ??= bin2hex(random_bytes(4));
        $this->issued[$reference] = true;
        $this->errorLogger->addLog($context, sprintf('[%s] %s', $reference, $entry));

        return $reference;
    }

    /**
     * Whether the exception is Magento's own reason, written for the person who made the call: a
     * LocalizedException with nothing but LocalizedExceptions behind it
     *
     * @param \Throwable $exception
     * @return bool
     */
    public function isMagentoReason(\Throwable $exception): bool
    {
        for ($link = $exception; $link !== null; $link = $link->getPrevious()) {
            if (!$link instanceof LocalizedException) {
                return false;
            }
        }

        return true;
    }

    private function describe(\Throwable $exception): string
    {
        return sprintf(
            '%s: %s at %s:%d',
            $exception::class,
            $this->mask($exception->getMessage()),
            $exception->getFile(),
            $exception->getLine()
        );
    }

    private function mask(string $message): string
    {
        return (string)preg_replace(
            array_keys(self::SECRETS),
            array_values(self::SECRETS),
            $this->piiHeuristic->mask($message)
        );
    }
}
