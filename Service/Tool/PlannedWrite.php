<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Tool;

use Closure;

/**
 * One snapshot supplies the card, the count, the comparison and the write. The fingerprint
 * and display details can be persisted. The executable plan never crosses a request boundary.
 */
final readonly class PlannedWrite
{
    /**
     * @param list<string> $impacts
     * @param Closure(): array<string, mixed> $apply
     */
    private function __construct(
        public ?string $fingerprint,
        public array $impacts,
        private Closure $apply,
        public ?string $refusal,
        public ?object $changes,
        public ?int $changeCount
    ) {
    }

    /**
     * @param list<string> $impacts
     * @param Closure(): array<string, mixed> $apply
     * @param object|null $changes What it writes, for the planner of a later write in the same confirmation
     */
    public static function ready(
        string $fingerprint,
        array $impacts,
        Closure $apply,
        ?object $changes = null,
        ?int $changeCount = null
    ): self {
        return new self($fingerprint, $impacts, $apply, null, $changes, $changeCount);
    }

    /**
     * @param int|null $changeCount Set when the count is known, so it still counts towards the confirmation limit
     */
    public static function refused(string $reason, ?int $changeCount = null): self
    {
        return new self(null, [], static fn (): array => ['error' => $reason], $reason, null, $changeCount);
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(): array
    {
        return ($this->apply)();
    }
}
