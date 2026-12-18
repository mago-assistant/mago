<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

interface AttributeCatalogInterface
{
    public function find(string $attributeCode): ?AttributeInfo;
}
