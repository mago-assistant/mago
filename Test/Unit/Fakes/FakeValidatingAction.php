<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Api\Skill\ActionInterface;
use MagoAssistant\Mago\Api\Skill\HistoryAwareActionInterface;
use MagoAssistant\Mago\Api\Skill\ValidatingActionInterface;
use MagoAssistant\Mago\Service\Privacy\PiiClass;

final class FakeValidatingAction implements ActionInterface, ValidatingActionInterface, HistoryAwareActionInterface
{
    /** @var array<int, array{history: array<int, array<string, mixed>>, turnStart: int}> Every withHistory() call */
    public array $historyCalls = [];

    /** @var array<string, mixed>|null The params of the last findRefusal(), null while it never ran */
    public ?array $validatedParams = null;

    /**
     * @param array<string, mixed>|null $refusal What findRefusal() answers; null to let the call go ahead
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

    public function findRefusal(array $params): ?array
    {
        $this->validatedParams = $params;

        return $this->refusal;
    }

    public function withHistory(array $params, array $history, int $turnStart): array
    {
        $this->historyCalls[] = ['history' => $history, 'turnStart' => $turnStart];
        $params['history_applied'] = true;

        return $params;
    }
}
