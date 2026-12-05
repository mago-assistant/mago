<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Api\Ai\PromptContributorInterface;

final class FakePromptContributor implements PromptContributorInterface
{
    /** @var list<array{int|null, int}> */
    public array $calls = [];

    public function __construct(private readonly string $text)
    {
    }

    public function contribute(?int $conversationId, int $adminUserId): string
    {
        $this->calls[] = [$conversationId, $adminUserId];

        return $this->text;
    }
}
