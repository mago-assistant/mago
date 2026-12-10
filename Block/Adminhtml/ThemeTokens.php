<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use MagoAssistant\Mago\Api\Config\RepositoryInterface as ConfigRepository;
use MagoAssistant\Mago\Model\Theme\AccentTokens;

/**
 * Emits the `--mago-*` custom properties (accent, brand palette, surfaces, font) that every Mago
 * screen styles itself with. Rendered as a child of the chat panel; a page that hosts Mago
 * without the panel can include it on its own.
 */
class ThemeTokens extends Template
{
    protected $_template = 'MagoAssistant_Mago::chat/theme-tokens.phtml';

    public function __construct(
        Context $context,
        private readonly ConfigRepository $configRepository,
        private readonly AccentTokens $accentTokens,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return array<string, string> accent-derived custom properties, name => value
     */
    public function getAccentTokens(): array
    {
        return $this->accentTokens->derive(
            $this->configRepository->getAccentColor(),
            $this->configRepository->getTextColor()
        );
    }
}
