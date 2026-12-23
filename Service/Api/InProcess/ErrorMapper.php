<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Api\InProcess;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Webapi\Exception as WebapiException;
use MagoAssistant\Mago\Service\Api\InProcess\Guard\DesignChangeRefusedException;
use MagoAssistant\Mago\Service\Error\ErrorReporter;

/**
 * Tools can quote or wrap the client's error in their own result. Choose the text here, while we
 * still know what failed. Even a localized route message can contain submitted or stored values.
 */
class ErrorMapper
{
    public const PERMISSION_DENIED = 'You do not have permission to access this data';
    public const NOT_FOUND = 'Resource not found';
    private const ALREADY_ATTACHED = 'The product is already attached.';

    public function __construct(
        private readonly ExceptionMaskerInterface $exceptionMasker,
        private readonly ErrorReporter $errorReporter
    ) {
    }

    /**
     * @return array{error: string}
     */
    public function toError(\Throwable $throwable): array
    {
        $message = $throwable instanceof LocalizedException ? $this->knownMessage($throwable) : null;

        return ['error' => $message ?? $this->errorReporter->reportRouteFailure($throwable)];
    }

    private function knownMessage(LocalizedException $exception): ?string
    {
        // Mago's own checks identify a missing permission or module before calling the service.
        if ($exception instanceof AccessDeniedException) {
            return self::PERMISSION_DENIED . '. ' . $exception->getLogMessage();
        }
        if ($exception instanceof DesignChangeRefusedException || $exception instanceof AsyncQueueUnavailableException) {
            return $exception->getLogMessage();
        }

        return match ($this->exceptionMasker->mask($exception)->getHttpCode()) {
            WebapiException::HTTP_UNAUTHORIZED, WebapiException::HTTP_FORBIDDEN => self::PERMISSION_DENIED,
            WebapiException::HTTP_NOT_FOUND => self::NOT_FOUND,
            // AddConfigurableVariantsAction recognises a link that already exists by its English text.
            WebapiException::HTTP_BAD_REQUEST => $exception->getRawMessage() === self::ALREADY_ATTACHED
                ? self::ALREADY_ATTACHED
                : null,
            default => null,
        };
    }
}
