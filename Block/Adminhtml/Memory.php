<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Backend\Model\Auth\Session;
use MagoAssistant\Mago\Service\Memory\AdminMemory;

class Memory extends Template
{
    public function __construct(
        Context $context,
        private readonly AdminMemory $adminMemory,
        private readonly Session $authSession,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function isEnabled(): bool
    {
        return $this->adminMemory->isEnabled($this->adminUserId());
    }

    /**
     * Every preference memory can hold, with the signed-in admin's saved value or null
     *
     * @return list<array{key: string, label: string, unit: string, default: int, min: int, max: int, value: ?int}>
     */
    public function getPreferences(): array
    {
        $saved = $this->adminMemory->saved($this->adminUserId());
        $rows = [];
        foreach (AdminMemory::DEFINITIONS as $key => $definition) {
            $rows[] = [
                'key' => $key,
                'label' => $definition['label'],
                'unit' => $definition['unit'],
                'default' => $definition['default'],
                'min' => $definition['min'],
                'max' => $definition['max'],
                'value' => $saved[$key] ?? null,
            ];
        }

        return $rows;
    }

    public function hasSavedValues(): bool
    {
        return $this->adminMemory->saved($this->adminUserId()) !== [];
    }

    /**
     * Sent back with every form, so a page left open in another tab cannot undo a change made since
     */
    public function getVersion(): int
    {
        return $this->adminMemory->version($this->adminUserId());
    }

    public function getSaveUrl(): string
    {
        return $this->getUrl('mago/memory/save');
    }

    private function adminUserId(): int
    {
        return (int)$this->authSession->getUser()?->getId();
    }
}
