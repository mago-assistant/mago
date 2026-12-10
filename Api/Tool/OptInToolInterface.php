<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Tool;

/**
 * A tool that is off until an admin is given it under Skills & Permissions.
 *
 * It is for a tool Mago did not write and cannot vouch for, such as one another module declares in
 * a manifest. Installing or updating that module must not by itself put the tool in front of the
 * model, so without an explicit per-user grant the tool is not offered to the model and every call
 * is refused. The grant comes on top of the tool's Magento resource; it never replaces it.
 *
 * @api
 */
interface OptInToolInterface extends ToolInterface
{
    /**
     * The module the tool comes from, as Magento names it (Vendor_Module), for the notice shown
     * before the tool is switched on.
     */
    public function getDeclaringModule(): string;
}
