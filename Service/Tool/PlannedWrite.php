<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Tool;

use Closure;

/**
 * One snapshot supplies the card, the comparison and the write. Only the fingerprint is
 * persisted alongside the card. The executable plan never crosses a request boundary.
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
        public ?string $refusal
    ) {
    }

    /**
     * @param list<string> $impacts
     * @param Closure(): array<string, mixed> $apply
     */
    public static function ready(string $fingerprint, array $impacts, Closure $apply): self
    {
        return new self($fingerprint, $impacts, $apply, null);
    }

    public static function refused(string $reason): self
    {
        return new self(null, [], static fn (): array => ['error' => $reason], $reason);
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(): array
    {
        return ($this->apply)();
    }
}
