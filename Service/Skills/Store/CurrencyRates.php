<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Store;

use MagoAssistant\Mago\Service\Skills\AbstractSkill;

class CurrencyRates extends AbstractSkill
{
    public function getName(): string
    {
        return 'currency_rates';
    }

    protected function getBaseDescription(): string
    {
        return 'Check the store\'s currency rates against the European Central Bank reference rates.';
    }

    public function getMagentoAcl(array $input = []): string
    {
        return 'Magento_CurrencySymbol::currency_rates';
    }
}
