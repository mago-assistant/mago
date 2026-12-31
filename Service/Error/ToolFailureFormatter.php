<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Error;

use Magento\Framework\Encryption\EncryptorInterface;
use MagoAssistant\Mago\Api\Tool\ToolError;
use MagoAssistant\Mago\Api\Tool\ToolErrorException;

/**
 * A failure replaces the whole result, including any public fields next to the diagnostic.
 * The tool can choose a code. Only Mago supplies the sentence and any support reference.
 * A partly completed write is the exception: its fields say what was already done, so they stay.
 */
class ToolFailureFormatter
{
    private const FAILURE = 'The tool failed. Check what changed before trying again.';
    private const REFERENCE = ' Reference: ';
    private const RESERVED = ['error' => true, 'error_code' => true];

    /** @var array<string,true> Legacy failures logged in this request; a call holds two copies of one */
    private array $loggedLegacy = [];

    public function __construct(
        private readonly ErrorReporter $reporter,
        private readonly EncryptorInterface $encryptor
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
     * The tool and action a call names, for the log. The action is the model's own text until it
     * turns out to be one, so anything that cannot be an action name is left out.
     *
     * @param string $toolName
     * @param array<array-key,mixed> $input
     */
    public static function sourceOf(string $toolName, array $input): string
    {
        $action = $input['action'] ?? null;

        return is_string($action) && preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $action) === 1
            ? $toolName . ' ' . $action
            : $toolName;
    }

    /**
     * What a failure may say next to its error: the fields of a partly completed write, or nothing.
     * They are not filtered here.
     *
     * @param array<array-key,mixed> $result
     * @return array<array-key,mixed>
     */
    public function progressOf(array $result): array
    {
        return ($result['error_code'] ?? null) === ToolError::PartlyCompleted->value
            ? array_diff_key($result, self::RESERVED)
            : [];
    }

    /**
     * @param array<array-key,mixed> $result
     * @param string $source The tool and action that failed, for the log
     * @return array{error:string,error_code?:string}
     */
    public function format(array $result, string $source = ''): array
    {
        $code = $result['error_code'] ?? null;
        $error = $result['error'] ?? null;
        $known = $this->knownError($result) ?? ($error instanceof ToolErrorException ? $error->toolError : null);
        if ($known === ToolError::PartlyCompleted && $error !== null) {
            $failure = $known->result();
            $failure['error'] .= self::REFERENCE . $this->log($error, $source);

            return $failure;
        }

        return $known?->result() ?? ['error' => self::FAILURE . self::REFERENCE . $this->log($error ?? $code, $source)];
    }

    /**
     * A stored result has already been classified and tokenised. Only replace failure records,
     * including those inside a list. A damaged or non-JSON result cannot be replayed as free text.
     */
    public function storedResult(string $content): string
    {
        $result = json_decode($content, true);
        if (!is_array($result)) {
            return (string)json_encode(['error' => $this->storedStatus($content)]);
        }
        $safe = $this->replay($result, true);

        return $safe === $result
            ? $content
            : (string)json_encode($safe, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The status on a stored call holds just the sentence. Keep only exact messages Mago issues.
     *
     * Any other text was stored before Mago had a failure format. It is replaced each time the
     * conversation is read, so its reference is derived from the text and stays the same. The hash
     * is keyed: a plain one would let the provider confirm a guess at the text.
     */
    public function storedStatus(string $message): string
    {
        if ($this->isIssued($message)) {
            return $message;
        }

        $reference = substr($this->encryptor->hash($message), 0, 8);
        if (!isset($this->loggedLegacy[$reference])) {
            $this->loggedLegacy[$reference] = true;
            $this->reporter->logMessage('Stored Tool Error', $message, $reference);
        }

        return self::FAILURE . self::REFERENCE . $reference;
    }

    private function isIssued(string $message): bool
    {
        foreach (ToolError::cases() as $code) {
            if ($message === $code->result()['error']) {
                return true;
            }
        }
        foreach ([self::FAILURE, ToolError::PartlyCompleted->result()['error']] as $sentence) {
            $prefix = $sentence . self::REFERENCE;
            if (str_starts_with($message, $prefix)
                && preg_match('/\A[a-f0-9]{8}\z/', substr($message, strlen($prefix))) === 1
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key,mixed> $result
     */
    private function knownError(array $result): ?ToolError
    {
        $code = $result['error_code'] ?? null;

        return is_string($code) ? ToolError::tryFrom($code) : null;
    }

    private function log(mixed $error, string $source): string
    {
        $context = rtrim('Tool Error ' . $source);

        return $error instanceof \Throwable
            ? $this->reporter->log($context, $error)
            : $this->reporter->logMessage($context, is_string($error) ? $error : 'Invalid tool error');
    }

    /**
     * @param array<array-key,mixed> $result
     * @param bool $topLevel
     * @return array<array-key,mixed>
     */
    private function replay(array $result, bool $topLevel): array
    {
        if ($this->isFailure($result, $topLevel)) {
            $result = $this->replayFailure($result) + $this->progressOf($result);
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

    /**
     * @param array<array-key,mixed> $result
     * @return array{error:string,error_code?:string}
     */
    private function replayFailure(array $result): array
    {
        $error = $result['error'] ?? $result['error_code'] ?? null;
        $known = $this->knownError($result);
        if ($known === null) {
            return ['error' => $this->storedStatus(is_string($error) ? $error : 'Invalid tool error')];
        }
        $failure = $known->result();
        if ($known === ToolError::PartlyCompleted && is_string($error) && $this->isIssued($error)) {
            $failure['error'] = $error;
        }

        return $failure;
    }
}
