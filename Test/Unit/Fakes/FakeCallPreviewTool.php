<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Api\Tool\CallPreviewToolInterface;
use MagoAssistant\Mago\Api\Tool\ToolInterface;
use MagoAssistant\Mago\Service\Privacy\PiiClass;

/**
 * A write tool that names the call its input comes down to, or fails to
 */
final class FakeCallPreviewTool implements ToolInterface, CallPreviewToolInterface
{
    public function __construct(
        private readonly string $name,
        private readonly ?\Throwable $failure = null
    ) {
    }

    public function getCallPreview(array $input): array
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return [[
            'method' => 'POST',
            'path' => '/V1/notes',
            'body' => ['note' => $input['note'] ?? null, 'status' => 'open'],
        ]];
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDescription(): string
    {
        return 'Fake write that previews its call';
    }

    public function getParameterSchema(): array
    {
        return ['type' => 'object', 'properties' => ['note' => ['type' => 'string']]];
    }

    public function execute(array $params): array
    {
        return ['success' => true];
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function isReadOnlyAction(array $input): bool
    {
        return false;
    }

    public function getInstructions(): string
    {
        return '';
    }

    public function getFieldClassification(string $action = ''): array
    {
        return [PiiClass::ANY => [PiiClass::PUBLIC]];
    }

    public function getMagentoAcl(array $input = []): string
    {
        return 'Magento_Backend::admin';
    }
}
