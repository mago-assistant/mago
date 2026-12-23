<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Api\Skill\ActionInterface;
use MagoAssistant\Mago\Api\Skill\AdminAwareValidatingActionInterface;
use MagoAssistant\Mago\Service\Privacy\PiiClass;

final class FakeAdminAwareAction implements ActionInterface, AdminAwareValidatingActionInterface
{
    /** @var array<int, array{params: array<string, mixed>, adminUserId: int}> */
    public array $refusalChecks = [];

    /**
     * @param array<string, mixed>|null $refusal What findRefusalFor() answers; null to let the call go ahead
     */
    public function __construct(private readonly string $name, private readonly ?array $refusal = null)
    {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDescription(): string
    {
        return $this->name . ' description';
    }

    public function getParameterSchema(): array
    {
        return [];
    }

    public function getAclResource(): ?string
    {
        return null;
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function execute(array $params, int $adminUserId): array
    {
        return ['executed' => $this->name];
    }

    public function getInstructions(): string
    {
        return '';
    }

    public function getFieldClassification(): array
    {
        return [PiiClass::ANY => [PiiClass::PUBLIC]];
    }

    public function findRefusalFor(array $params, int $adminUserId): ?array
    {
        $this->refusalChecks[] = ['params' => $params, 'adminUserId' => $adminUserId];

        return $this->refusal;
    }
}
