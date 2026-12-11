<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace Acme\IssueTracker\Service\Skills;

use MagoAssistant\Mago\Api\Tool\ToolInterface;

/**
 * A tool as an add-on module ships it: a class in the add-on's own namespace.
 */
final class AddOnTool implements ToolInterface
{
    public function getName(): string
    {
        return 'issue_tracker';
    }

    public function getDescription(): string
    {
        return 'Issues';
    }

    public function getParameterSchema(): array
    {
        return ['type' => 'object', 'properties' => []];
    }

    public function execute(array $params): array
    {
        return [];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function isReadOnlyAction(array $input): bool
    {
        return true;
    }

    public function getInstructions(): string
    {
        return '';
    }

    public function getFieldClassification(string $action = ''): array
    {
        return [];
    }

    public function getMagentoAcl(array $input = []): string
    {
        return 'Magento_Backend::admin';
    }
}
