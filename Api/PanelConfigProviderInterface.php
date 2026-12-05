<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api;

/**
 * Adds keys to window.MAGO_CONFIG, the object the chat panel script reads its settings from.
 *
 * Register an implementation in di.xml on MagoAssistant\Mago\Block\Adminhtml\ChatPanel:
 *
 *     <argument name="panelConfigProviders" xsi:type="array">
 *         <item name="my_module" xsi:type="object">Vendor\Module\Model\MyPanelConfig</item>
 *     </argument>
 *
 * Mago's own keys always win: a provider cannot replace one, only add its own. Between providers,
 * the one registered later wins. The returned array must be JSON serialisable.
 *
 * The panel is built on every admin page, also when the assistant is hidden, so a provider's
 * constructor must stay cheap: inject heavy dependencies as Proxy.
 *
 * @api
 */
interface PanelConfigProviderInterface
{
    /**
     * @return array<string, mixed>
     */
    public function getConfig(): array;
}
