<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Tool;

use MagoAssistant\Mago\Api\Tool\OptInToolInterface;
use MagoAssistant\Mago\Api\Tool\ToolInterface;

/**
 * The module a tool comes from, for the Skills & Permissions page: "Mago" for a tool of this
 * module, the module that declared it for a tool from a manifest, and Vendor_Module read from the
 * class namespace for an add-on's PHP tool.
 */
final class ToolModule
{
    public const OWN = 'Mago';
    private const OWN_NAMESPACE = 'MagoAssistant\\Mago\\';

    public function of(ToolInterface $tool): string
    {
        if ($tool instanceof OptInToolInterface) {
            return $tool->getDeclaringModule();
        }

        $class = get_class($tool);
        if (str_starts_with($class, self::OWN_NAMESPACE)) {
            return self::OWN;
        }
        $segments = explode('\\', $class);

        return isset($segments[1]) ? $segments[0] . '_' . $segments[1] : self::OWN;
    }
}
