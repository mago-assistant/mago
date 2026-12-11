<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Api\Tool\OptInToolInterface;
use MagoAssistant\Mago\Service\Privacy\PiiClass;

/**
 * A tool from another module, as a manifest gives one: guarded by a Magento resource and off until
 * an admin is given it. Its read actions are those listed in $readActions.
 */
final class FakeOptInTool implements OptInToolInterface
{
    /**
     * @param string[] $actions
     * @param string[] $readActions
     */
    public function __construct(
        private readonly string $name,
        private readonly array $actions,
        private readonly array $readActions,
        private readonly string $magentoAcl = 'Vendor_Returns::rma',
        private readonly string $module = 'Vendor_Returns'
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDescription(): string
    {
        return 'Fake tool of ' . $this->module . ' with actions ' . implode(', ', $this->actions);
    }

    public function getParameterSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['action' => ['type' => 'string', 'enum' => $this->actions]],
            'required' => ['action'],
        ];
    }

    public function execute(array $params): array
    {
        return ['executed' => $params['action'] ?? ''];
    }

    public function isReadOnly(): bool
    {
        return $this->readActions === $this->actions;
    }

    public function isReadOnlyAction(array $input): bool
    {
        // Without an action named the tool answers for itself, as a manifest tool does
        return isset($input['action'])
            ? in_array($input['action'], $this->readActions, true)
            : $this->isReadOnly();
    }

    public function getInstructions(): string
    {
        return '';
    }

    public function getFieldClassification(string $action = ''): array
    {
        return [PiiClass::ANY => [PiiClass::STRIP]];
    }

    public function getMagentoAcl(array $input = []): string
    {
        return $this->magentoAcl;
    }

    public function getDeclaringModule(): string
    {
        return $this->module;
    }
}
