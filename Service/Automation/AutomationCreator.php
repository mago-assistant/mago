<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation;

use MagoAssistant\Mago\Api\Automation\AutomationException;
use MagoAssistant\Mago\Api\Automation\NewAutomation;
use MagoAssistant\Mago\Api\Automation\PreviewableAutomationInterface;
use MagoAssistant\Mago\Api\Automation\Recipients;
use MagoAssistant\Mago\Api\Automation\Schedule;
use MagoAssistant\Mago\Model\Automation\AutomationRepositoryInterface;
use MagoAssistant\Mago\Model\Config\AutomationsConfig;
use MagoAssistant\Mago\Service\Acl\AdminAccess;
use MagoAssistant\Mago\Service\Time\StoreTimezoneInterface;
use Psr\Clock\ClockInterface;

/**
 * Checks and saves a new automation: automations are switched on, the type exists, the definition
 * is valid, and the admin who approves it holds every permission it will run with.
 */
class AutomationCreator
{
    public const ACL_MANAGE = 'MagoAssistant_Mago::automations_manage';

    private const MAX_NAME_LENGTH = 120;
    private const DATE_FORMAT = 'l j F Y, H:i';

    public function __construct(
        private readonly AutomationsConfig $config,
        private readonly AutomationHandlerPool $handlerPool,
        private readonly AdminAccess $adminAccess,
        private readonly AutomationRepositoryInterface $automations,
        private readonly ClockInterface $clock,
        private readonly StoreTimezoneInterface $storeTimezone
    ) {
    }

    /**
     * @param array<string, mixed> $params name, schedule, recipients and the definition of the type
     * @param int|null $adminUserId The approving admin; without one the permissions are not checked yet
     * @throws AutomationException
     */
    public function prepare(string $type, array $params, ?int $adminUserId): PreparedAutomation
    {
        if (!$this->config->isEnabled()) {
            throw AutomationException::because('Automations are switched off under Stores > Configuration > Mago Assistant > General > Automations.');
        }
        $handler = $this->handlerPool->get($type)
            ?? throw AutomationException::because(sprintf('Mago cannot run automations of the kind "%s".', $type));

        $name = mb_substr(trim((string)($params['name'] ?? '')), 0, self::MAX_NAME_LENGTH);
        if ($name === '') {
            throw AutomationException::because('Give the automation a short name, e.g. "Monday revenue overview".');
        }
        $schedule = Schedule::fromArray(is_array($params['schedule'] ?? null) ? $params['schedule'] : []);
        $recipients = Recipients::fromArray(is_array($params['recipients'] ?? null) ? $params['recipients'] : []);
        $definition = $handler->normalise($params);

        $denial = $adminUserId === null ? null : $this->adminAccess->denialReason(
            $adminUserId,
            array_merge([self::ACL_MANAGE], $handler->getRequiredAclResources($definition))
        );
        if ($denial !== null) {
            throw AutomationException::because(str_replace('The admin user it runs as', 'You', $denial));
        }

        return new PreparedAutomation(
            new NewAutomation((int)$adminUserId, $name, $type, $definition, $schedule, $recipients),
            $handler->describe($definition),
            $schedule->nextRunAfter($this->clock->now(), $this->storeTimezone->timezone()),
            $handler instanceof PreviewableAutomationInterface ? $handler->preview($definition) : ''
        );
    }

    public function create(PreparedAutomation $prepared): int
    {
        return $this->automations->create($prepared->automation, $prepared->firstRunAt);
    }

    /**
     * The first run in the store's time, e.g. "Monday 21 December 2026, 09:00"
     */
    public function firstRun(PreparedAutomation $prepared): string
    {
        return $prepared->firstRunAt->setTimezone($this->storeTimezone->timezone())->format(self::DATE_FORMAT);
    }

    /**
     * The lines of the confirmation card
     *
     * @return list<string>
     */
    public function cardLines(PreparedAutomation $prepared, string $ownerName, string $safetyLine): array
    {
        $automation = $prepared->automation;
        $firstRun = $this->firstRun($prepared);

        return array_values(array_filter([
            sprintf('Creates the automation "%s": %s', $automation->name, $prepared->description),
            $prepared->preview,
            sprintf('When: %s. First run: %s.', $automation->schedule->describe(), $firstRun),
            sprintf('Who hears about it: %s.', $automation->recipients->describe($ownerName)),
            sprintf('It runs as %s, with your permissions, checked before every run.', $ownerName),
            $safetyLine,
            'Pause or delete it any time under Stores > Mago Assistant > Automations.',
        ]));
    }
}
