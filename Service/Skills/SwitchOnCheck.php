<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills;

use MagoAssistant\Mago\Api\Tool\ToolInterface;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Tool\Verify\CheckStatus;
use MagoAssistant\Mago\Service\Tool\Verify\ToolVerifier;

/**
 * What mago:tool:verify finds wrong with a tool, for the moment an admin switches it on: a tool
 * from another module that fails a check is not given to anyone, and its warnings are shown next
 * to the notice the admin confirms. Nothing is called; only the tool's declarations are read.
 */
class SwitchOnCheck
{
    private const LOG_CONTEXT = 'SwitchOnCheck';

    public function __construct(
        private readonly ToolVerifier $toolVerifier,
        private readonly ErrorReporter $errorReporter
    ) {
    }

    /**
     * A check that cannot be made counts as a failure: a tool nobody could look at is not switched on.
     *
     * @return array{failures: list<string>, warnings: list<string>}
     */
    public function of(ToolInterface $tool): array
    {
        try {
            $checks = $this->toolVerifier->inspect($tool, []);
        } catch (\Throwable $exception) {
            return [
                'failures' => [
                    'The skill could not be checked. Reference: '
                    . $this->errorReporter->log(self::LOG_CONTEXT, $exception),
                ],
                'warnings' => [],
            ];
        }

        $found = ['failures' => [], 'warnings' => []];
        foreach ($checks as $check) {
            if ($check->status === CheckStatus::Failure) {
                $found['failures'][] = $check->message;
            } elseif ($check->status === CheckStatus::Warning) {
                $found['warnings'][] = $check->message;
            }
        }

        return $found;
    }
}
