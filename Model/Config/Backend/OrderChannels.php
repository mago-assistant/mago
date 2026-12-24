<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Config\Backend;

use Magento\Config\Model\Config\Backend\Serialized\ArraySerialized;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\ValidatorException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Service\Skills\Sales\OrderManager\Document\OrderChannels as OrderChannelsService;

class OrderChannels extends ArraySerialized
{
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly OrderChannelsService $orderChannels,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = [],
        ?Json $serializer = null
    ) {
        parent::__construct(
            $context,
            $registry,
            $config,
            $cacheTypeList,
            $resource,
            $resourceCollection,
            $data,
            $serializer
        );
    }

    /**
     * Refuse a new or changed channel that cannot match: a typo in a group name would otherwise read as
     * "no orders". A saved channel is not checked again, so renaming a group does not block saving the rest
     * of the section.
     *
     * @throws ValidatorException
     */
    public function beforeSave(): self
    {
        $rows = $this->getData('value');
        $saved = json_decode((string)$this->getOldValue(), true);
        $saved = is_array($saved) ? array_values($saved) : [];
        $channels = [];
        foreach (is_array($rows) ? $rows : [] as $id => $row) {
            if (!is_array($row)) {
                continue;
            }

            $channel = [
                'name' => trim((string)($row['name'] ?? '')),
                'source' => trim((string)($row['source'] ?? '')),
                'field' => trim((string)($row['field'] ?? '')),
                'value' => trim((string)($row['value'] ?? '')),
            ];

            $this->validate($channel, array_column($channels, 'name'), in_array($channel, $saved, true));
            $channels[$id] = $channel;
        }

        $this->setData('value', $channels);
        parent::beforeSave();

        return $this;
    }

    /**
     * @param array{name: string, source: string, field: string, value: string} $channel
     * @param string[] $otherNames
     * @throws ValidatorException
     */
    private function validate(array $channel, array $otherNames, bool $isSaved): void
    {
        if ($channel['name'] === '' || $channel['value'] === '') {
            throw new ValidatorException(__('Every order channel needs a name and a value.'));
        }

        if (in_array(mb_strtolower($channel['name']), array_map(mb_strtolower(...), $otherNames), true)) {
            throw new ValidatorException(__('There are two order channels called "%1".', $channel['name']));
        }

        if ($isSaved) {
            return;
        }

        try {
            $this->orderChannels->condition($channel);
        } catch (\InvalidArgumentException $exception) {
            throw new ValidatorException(
                __('Order channel "%1" cannot be saved. %2.', $channel['name'], $exception->getMessage())
            );
        }
    }
}
