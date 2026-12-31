<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Handler;

use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Api\Automation\AutomationException;
use MagoAssistant\Mago\Api\Automation\AutomationHandlerInterface;
use MagoAssistant\Mago\Api\Automation\RunResult;
use MagoAssistant\Mago\Api\Automation\RunStatus;
use Psr\Clock\ClockInterface;

/**
 * Keeps an eye on things inside Magento that should keep happening: a cron job of an integration that
 * must keep succeeding, or orders and reviews that must keep coming in. It speaks up when a check
 * starts failing and once more when it is back to normal, and stays quiet in between.
 */
class HealthCheckHandler implements AutomationHandlerInterface
{
    public const TYPE = 'health_check';

    private const STATE_FAILING = 'failing';
    private const MAX_CHECKS = 10;

    public function __construct(
        private readonly HealthProbeInterface $probe,
        private readonly ClockInterface $clock
    ) {
    }

    public function normalise(array $definition): array
    {
        $checks = array_values(array_filter(is_array($definition['checks'] ?? null) ? $definition['checks'] : [], 'is_array'));
        if ($checks === [] || count($checks) > self::MAX_CHECKS) {
            throw AutomationException::because(sprintf('A health check has between 1 and %d checks.', self::MAX_CHECKS));
        }

        return ['checks' => array_map(static fn (array $check): array => HealthCheck::fromArray($check)->toArray(), $checks)];
    }

    public function describe(array $definition): string
    {
        $checks = array_map(static fn (HealthCheck $check): string => $check->describe(), $this->checks($definition));
        $last = array_pop($checks);
        $all = $checks === [] ? (string)$last : (string)__('%1 and that %2', implode(', that ', $checks), $last);

        return (string)__('Checks that %1. Tells you when that stops, and again when it works again.', $all);
    }

    public function getRequiredAclResources(array $definition): array
    {
        return array_values(array_unique(array_map(static fn (HealthCheck $check): string => $check->acl(), $this->checks($definition))));
    }

    public function run(Automation $automation): RunResult
    {
        $now = $this->clock->now();
        $problems = [];
        foreach ($this->checks($automation->definition) as $check) {
            $problem = $this->probe->problem($check, $now);
            if ($problem !== null) {
                $problems[$check->key()] = $problem;
            }
        }

        $wasFailing = array_map('strval', (array)($automation->state[self::STATE_FAILING] ?? []));
        $newProblems = array_diff_key($problems, array_flip($wasFailing));
        $names = [];
        foreach ($this->checks($automation->definition) as $check) {
            $names[$check->key()] = $check->name();
        }
        $recovered = array_values(array_map(
            static fn (string $key): string => $names[$key] ?? $key,
            array_diff($wasFailing, array_keys($problems))
        ));
        $state = [self::STATE_FAILING => array_keys($problems)];

        if ($newProblems === [] && $recovered === [] && $problems === []) {
            return new RunResult(RunStatus::NothingToDo, (string)__('Everything is fine.'), state: $state);
        }
        if ($newProblems === [] && $recovered === []) {
            return new RunResult(
                RunStatus::StillFailing,
                (string)__('Still not working, you were told when it stopped: %1', implode(' ', array_values($problems))),
                state: $state
            );
        }

        return new RunResult(
            $newProblems === [] ? RunStatus::Succeeded : RunStatus::NeedsAttention,
            $newProblems === []
                ? (string)__('Working again: %1.', implode(', ', $recovered))
                : implode(' ', array_values($newProblems)),
            $newProblems === [] ? (string)__('%1: back to normal', $automation->name) : (string)__('%1: something stopped working', $automation->name),
            $this->message($newProblems, $recovered),
            state: $state
        );
    }

    /**
     * @param array<string, string> $newProblems
     * @param list<string> $recovered
     */
    private function message(array $newProblems, array $recovered): string
    {
        return implode("\n\n", array_filter([
            $newProblems === [] ? '' : (string)__('This stopped working:') . "\n\n" . implode("\n", array_map(
                static fn (string $problem): string => '- ' . $problem,
                array_values($newProblems)
            )),
            $recovered === [] ? '' : (string)__('Working again: %1.', implode(', ', $recovered)),
        ]));
    }

    /**
     * @param array<string, mixed> $definition
     * @return list<HealthCheck>
     */
    private function checks(array $definition): array
    {
        $checks = [];
        foreach ((array)($definition['checks'] ?? []) as $check) {
            try {
                $checks[] = HealthCheck::fromArray(is_array($check) ? $check : []);
            } catch (AutomationException) {
                continue;
            }
        }

        return $checks;
    }
}
