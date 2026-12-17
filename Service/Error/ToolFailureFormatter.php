<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Error;

use MagoAssistant\Mago\Api\Tool\ToolError;
use MagoAssistant\Mago\Api\Tool\ToolErrorException;

/**
 * A failure replaces the whole result, including any public fields next to the diagnostic.
 * The tool can choose a code. Only Mago supplies the sentence and any support reference.
 */
class ToolFailureFormatter
{
    private const FAILURE = 'The tool failed. Check what changed before trying again. Reference: ';

    /** @var array<string,string> One reference for the two copies of a legacy failure in this request */
    private array $legacyFailures = [];

    public function __construct(
        private readonly ErrorReporter $reporter
    ) {
    }

    /**
     * The top-level error always marks failure. Inside a record an integer can be a
     * classified count, for example cron_status reports last_24h.error.
     *
     * @param array<array-key,mixed> $result
     * @param bool $topLevel
     */
    public function isFailure(array $result, bool $topLevel): bool
    {
        return isset($result['error_code'])
            || (isset($result['error']) && ($topLevel || !is_int($result['error'])));
    }

    /**
     * @param array<array-key,mixed> $result
     * @return array{error:string,error_code?:string}
     */
    public function format(array $result): array
    {
        $code = $result['error_code'] ?? null;
        $known = is_string($code) ? ToolError::tryFrom($code) : null;
        if ($known !== null) {
            return $known->result();
        }

        $error = $result['error'] ?? $code;
        if ($error instanceof ToolErrorException) {
            return $error->toolError->result();
        }
        $reference = $error instanceof \Throwable
            ? $this->reporter->log('Tool Error', $error)
            : $this->reporter->logMessage('Tool Error', is_string($error) ? $error : 'Invalid tool error');

        return ['error' => self::FAILURE . $reference];
    }

    /**
     * A stored result has already been classified and tokenised. Only replace failure records,
     * including those inside a list. A damaged or non-JSON result cannot be replayed as free text.
     */
    public function storedResult(string $content): string
    {
        $result = json_decode($content, true);
        if (!is_array($result)) {
            return (string)json_encode($this->format(['error' => $content]));
        }
        $safe = $this->replay($result, true);

        return $safe === $result
            ? $content
            : (string)json_encode($safe, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The status on a stored call holds just the sentence. Keep only exact messages Mago issues.
     */
    public function storedStatus(string $message): string
    {
        foreach (ToolError::cases() as $code) {
            if ($message === $code->result()['error']) {
                return $message;
            }
        }
        if (str_starts_with($message, self::FAILURE)
            && preg_match('/\A[a-f0-9]{8}\z/', substr($message, strlen(self::FAILURE))) === 1
        ) {
            return $message;
        }

        return $this->legacyFailures[hash('sha256', $message)] ??= self::FAILURE
            . $this->reporter->logMessage('Stored Tool Error', $message);
    }

    /**
     * @param array<array-key,mixed> $result
     * @param bool $topLevel
     * @return array<array-key,mixed>
     */
    private function replay(array $result, bool $topLevel): array
    {
        if ($this->isFailure($result, $topLevel)) {
            return !isset($result['error_code']) && is_string($result['error'] ?? null)
                ? ['error' => $this->storedStatus($result['error'])]
                : $this->format($result);
        }
        foreach ($result as $key => $value) {
            if (is_array($value)) {
                $safe = $this->replay($value, false);
                if ($safe !== $value) {
                    $result[$key] = $safe;
                }
            }
        }

        return $result;
    }
}
