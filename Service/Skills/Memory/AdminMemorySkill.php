<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Memory;

use MagoAssistant\Mago\Service\Skills\AbstractSkill;

/**
 * Saves a report default the admin asked Mago to remember, after the admin approved it on the card
 */
class AdminMemorySkill extends AbstractSkill
{
    public function getName(): string
    {
        return 'memory';
    }

    public function getMagentoAcl(array $input = []): string
    {
        return 'MagoAssistant_Mago::assistant_read';
    }

    protected function getBaseDescription(): string
    {
        return 'Remember a report default for this administrator, after they approve it. Only when the '
            . 'administrator asks to remember a value for future reports ("remember that low stock means fewer '
            . 'than 20 for me"). A value for one report only goes into that report\'s own input and is not '
            . 'saved. The administrator manages saved values under Stores > Mago Assistant > My Memory.';
    }
}
