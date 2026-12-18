<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Ui\Component\Listing\Column;

use Magento\Framework\Escaper;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;

/**
 * A Change Log cell as a link: the product to its edit page, the job to its page. Which one the
 * column shows is set by its "link" argument in the listing XML.
 */
class ChangeLogLinks extends Column
{
    public const LINK_PRODUCT = 'product';
    public const LINK_JOB = 'job';

    private const PRODUCT_ENTITY = 'product';

    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly UrlInterface $urlBuilder,
        private readonly Escaper $escaper,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    public function prepareDataSource(array $dataSource): array
    {
        $name = (string)$this->getData('name');
        $link = (string)$this->getData('link');
        $dataSource['data']['items'] = array_map(
            fn (array $item): array => [$name => $link === self::LINK_JOB ? $this->job($item) : $this->product($item)] + $item,
            $dataSource['data']['items'] ?? []
        );

        return $dataSource;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function product(array $item): string
    {
        $label = $this->escaper->escapeHtml((string)(($item['entity_label'] ?? '') ?: ($item['entity_ref'] ?? '')));
        if (($item['entity_type'] ?? '') !== self::PRODUCT_ENTITY) {
            return $label;
        }

        return sprintf(
            '<a href="%s">%s</a>',
            $this->escaper->escapeUrl($this->urlBuilder->getUrl('catalog/product/edit', ['id' => (int)$item['entity_ref']])),
            $label
        );
    }

    /**
     * @param array<string, mixed> $item
     */
    private function job(array $item): string
    {
        if ((int)($item['job_id'] ?? 0) === 0) {
            return '';
        }

        return sprintf(
            '<a href="%s">%s</a>',
            $this->escaper->escapeUrl($this->urlBuilder->getUrl('mago/jobs/view', ['id' => (int)$item['job_id']])),
            $this->escaper->escapeHtml(sprintf('#%d %s', (int)$item['job_id'], (string)($item['job_title'] ?? '')))
        );
    }
}
