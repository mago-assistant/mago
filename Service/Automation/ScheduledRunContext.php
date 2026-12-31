<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation;

use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

/**
 * Whether the chat turn being answered is a scheduled run, with nobody reading along
 */
class ScheduledRunContext implements ResetAfterRequestInterface
{
    private bool $isActive = false;

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function during(callable $work): mixed
    {
        $this->isActive = true;
        try {
            return $work();
        } finally {
            $this->isActive = false;
        }
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function _resetState(): void
    {
        $this->isActive = false;
    }
}
