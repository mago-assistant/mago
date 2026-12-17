<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Block\Adminhtml\System\Config;

use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use MagoAssistant\Mago\Api\Config\RepositoryInterface as ConfigRepository;
use MagoAssistant\Mago\Service\Addons\AddonFeed;

class VersionField extends Field
{
    public function __construct(
        Context $context,
        private readonly ConfigRepository $configRepository,
        private readonly AddonFeed $addonFeed,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function render(AbstractElement $element): string
    {
        $element->unsScope()->unsCanUseWebsiteValue()->unsCanUseDefaultValue();
        return parent::render($element);
    }

    protected function _getElementHtml(AbstractElement $element): string
    {
        $parts = ['<strong>' . $this->escapeHtml($this->configRepository->getExtensionVersion()) . '</strong>'];

        $update = $this->addonFeed->getCoreUpdate();
        if ($update !== null) {
            $parts[] = $this->escapeHtml((string)__('New version %1 is available', $update['version']));
        }
        if ($update !== null && $update['changelog_url'] !== '') {
            $parts[] = sprintf(
                '<a href="%s" target="_blank" rel="noopener noreferrer" aria-label="%s">%s</a>',
                $this->escapeUrl($update['changelog_url']),
                $this->escapeHtmlAttr((string)__('View changes in %1 (opens in a new tab)', $update['version'])),
                $this->escapeHtml((string)__('View changes'))
            );
        }

        return implode(' &middot; ', $parts);
    }
}
