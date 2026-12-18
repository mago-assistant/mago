<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Automation\Automations;

use MagoAssistant\Mago\Api\Automation\AutomationException;
use MagoAssistant\Mago\Api\Skill\CautionedActionInterface;
use MagoAssistant\Mago\Api\Skill\ValidatingActionInterface;
use MagoAssistant\Mago\Model\Config\AutomationsConfig;
use MagoAssistant\Mago\Service\Acl\AdminNames;
use MagoAssistant\Mago\Service\Automation\AutomationCreator;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;

/**
 * Sets up one kind of automation, after the admin approved it on a card that says what it does, when,
 * who hears about it and what it may do on its own
 */
class CreateAutomationAction implements CautionedActionInterface, ValidatingActionInterface
{
    /**
     * After the confirmation the AI no longer sees what it looked up for the card; without this it
     * guesses what the automation will do and can contradict the card the admin just approved
     */
    private const APPROVED_NOTE = 'The admin approved this automation on a card that said exactly what is in '
        . 'approved_by_admin. Describe it from those lines and do not guess other numbers.';

    public function __construct(
        private readonly AutomationKindInterface $kind,
        private readonly AutomationCreator $creator,
        private readonly AdminNames $adminNames,
        private readonly AutomationsConfig $config,
        private readonly SecureAdminUrl $secureAdminUrl
    ) {
    }

    public function getName(): string
    {
        return $this->kind->getActionName();
    }

    public function getDescription(): string
    {
        return $this->kind->getDescription();
    }

    public function getParameterSchema(): array
    {
        return AutomationParameters::common() + $this->kind->getParameterSchema();
    }

    public function getAclResource(): ?string
    {
        return AutomationCreator::ACL_MANAGE;
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function getFieldClassification(): array
    {
        return [
            'success' => [PiiClass::PUBLIC],
            'error' => [PiiClass::PUBLIC],
            'automation_id' => [PiiClass::PUBLIC],
            'automation_url' => [PiiClass::TOKENISE, 'url'],
            'message' => [PiiClass::PUBLIC],
            'approved_by_admin' => [PiiClass::PUBLIC],
            'note' => [PiiClass::PUBLIC],
        ];
    }

    public function getInstructions(): string
    {
        return 'Say the automation is set up and when it first runs, using the date from the result as it is. Link it '
            . 'as [its page](automation_url), where it can be paused and its runs are listed.';
    }

    public function findRefusal(array $params): ?array
    {
        try {
            $this->creator->prepare($this->kind->getType(), $params, null);
        } catch (AutomationException $exception) {
            return ['error' => $exception->getMessage()];
        }

        return null;
    }

    public function getCautions(array $params, int $adminUserId): array
    {
        try {
            $prepared = $this->creator->prepare($this->kind->getType(), $params, $adminUserId);
        } catch (AutomationException) {
            return [];
        }

        return $this->creator->cardLines(
            $prepared,
            $this->adminNames->username($adminUserId),
            $this->kind->getSafetyLine($this->config->maxChangesPerRun(), $params)
        );
    }

    public function execute(array $params, int $adminUserId): array
    {
        try {
            $prepared = $this->creator->prepare($this->kind->getType(), $params, $adminUserId);
            $automationId = $this->creator->create($prepared);
        } catch (AutomationException $exception) {
            return ['error' => $exception->getMessage()];
        }

        return [
            'success' => true,
            'automation_id' => $automationId,
            'automation_url' => $this->secureAdminUrl->getUrl('mago/automations/view', ['id' => $automationId]),
            'message' => sprintf(
                'Created automation #%d "%s". %s, in the store timezone. First run: %s.',
                $automationId,
                $prepared->automation->name,
                $prepared->automation->schedule->describe(),
                $this->creator->firstRun($prepared)
            ),
            'approved_by_admin' => array_values(array_filter([$prepared->description, $prepared->preview])),
            'note' => self::APPROVED_NOTE,
        ];
    }
}
