<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Acl;

use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

/**
 * The admin user that background work (a job or an automation) runs as. Outside a request there is
 * no session or token to say who is acting, so the runner names the admin here for the duration of
 * the work, and Plugin\Framework\AnswerForActingAdmin answers Magento's permission checks for that admin.
 */
class ActingAdmin implements ResetAfterRequestInterface
{
    private ?int $adminUserId = null;

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function runAs(int $adminUserId, callable $work): mixed
    {
        $previous = $this->adminUserId;
        $this->adminUserId = $adminUserId;

        try {
            return $work();
        } finally {
            $this->adminUserId = $previous;
        }
    }

    public function adminUserId(): ?int
    {
        return $this->adminUserId;
    }

    public function _resetState(): void
    {
        $this->adminUserId = null;
    }
}
