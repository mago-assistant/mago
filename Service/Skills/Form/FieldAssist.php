<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Form;

use MagoAssistant\Mago\Service\Skills\AbstractSkill;

/**
 * The one tool a field assist turn proposes values with. It is not in the ToolRegistry list, so the
 * chat panel, the Skills grid and the slash legend never see it: RestrictToolsDuringInlineTurn
 * hands it to the model only during a field assist turn, and only to an admin who may stage values.
 */
class FieldAssist extends AbstractSkill
{
    public const NAME = 'field_assist';

    public function getName(): string
    {
        return self::NAME;
    }

    /**
     * Same floor as page_form: what guards a call is the admin page the form is on, which the
     * action checks through PageAccess.
     */
    public function getMagentoAcl(array $input = []): string
    {
        return 'Magento_Backend::admin';
    }

    protected function getBaseDescription(): string
    {
        return 'Propose new values for fields of the admin form the administrator is working on. The '
            . 'proposal is shown next to the field as a preview; nothing changes until the administrator '
            . 'clicks Apply, and nothing is saved until they click Save on the page.';
    }
}
