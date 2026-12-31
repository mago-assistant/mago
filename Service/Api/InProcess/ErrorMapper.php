<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Api\InProcess;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Webapi\Exception as WebapiException;
use MagoAssistant\Mago\Api\Tool\ToolError;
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
     * @return array{error: string, error_code?: string}
     */
    public function toError(\Throwable $throwable): array
    {
        $known = $throwable instanceof LocalizedException ? $this->knownFailure($throwable) : null;

        return $known ?? ['error' => $this->errorReporter->reportRouteFailure($throwable)];
    }

    /**
     * The code lets a tool hand the result on as it is and still tell the merchant what to do (#440)
     *
     * @return array{error: string, error_code?: string}|null
     */
    private function knownFailure(LocalizedException $exception): ?array
    {
        // Mago's own checks identify a missing permission or module before calling the service.
        if ($exception instanceof AccessDeniedException) {
            return $this->denied(self::PERMISSION_DENIED . '. ' . $exception->getLogMessage());
        }
        if ($exception instanceof DesignChangeRefusedException) {
            return $this->denied($exception->getLogMessage());
        }
        if ($exception instanceof AsyncQueueUnavailableException) {
            return ['error' => $exception->getLogMessage()];
        }

        return match ($this->exceptionMasker->mask($exception)->getHttpCode()) {
            WebapiException::HTTP_UNAUTHORIZED,
            WebapiException::HTTP_FORBIDDEN => $this->denied(self::PERMISSION_DENIED),
            WebapiException::HTTP_NOT_FOUND => [
                'error' => self::NOT_FOUND,
                'error_code' => ToolError::NotFound->value,
            ],
            // AddConfigurableVariantsAction recognises a link that already exists by its English text.
            WebapiException::HTTP_BAD_REQUEST => $exception->getRawMessage() === self::ALREADY_ATTACHED
                ? ['error' => self::ALREADY_ATTACHED]
                : null,
            default => null,
        };
    }

    /**
     * @return array{error: string, error_code: string}
     */
    private function denied(string $message): array
    {
        return ['error' => $message, 'error_code' => ToolError::AccessDenied->value];
    }
}
