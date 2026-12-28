<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Guardrail;

/**
 * A merchant rule that allows or denies a write through Mago, such as a cap on the discount one role
 * may create. Register an implementation in di.xml on MagoAssistant\Mago\Service\Guardrail\Guardrails:
 *
 *     <type name="MagoAssistant\Mago\Service\Guardrail\Guardrails">
 *         <arguments>
 *             <argument name="guardrails" xsi:type="array">
 *                 <item name="my_module" xsi:type="object">Vendor\Module\Model\MyGuardrail</item>
 *             </argument>
 *         </arguments>
 *     </type>
 *
 * Asked for every write that needs confirmation, after Mago's own permission checks: once before the
 * card is shown and again, with current data, just before the confirmed calls run. Any denial wins,
 * whatever the order of registration, and a guardrail that throws blocks the write. A guardrail can
 * only take away: allowing does not skip a permission check or the confirmation.
 *
 * @api
 */
interface GuardrailInterface
{
    /**
     * Inspect the call; never change anything here
     */
    public function evaluate(ActionContext $context): GuardrailDecision;
}
