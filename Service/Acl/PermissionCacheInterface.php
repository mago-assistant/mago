<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Acl;

/**
 * What a long-lived process remembered about admin permissions
 */
interface PermissionCacheInterface
{
    /**
     * Forget it, so the next permission check reads the current state
     */
    public function forget(): void;
}
