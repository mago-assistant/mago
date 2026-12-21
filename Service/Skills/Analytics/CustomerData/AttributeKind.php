<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Analytics\CustomerData;

/**
 * What a customer attribute can hold. Everything but Text is constrained: it cannot carry free text.
 */
enum AttributeKind
{
    case Boolean;
    case Number;
    case Option;
    case Options;
    case Text;
}
