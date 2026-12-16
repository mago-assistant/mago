<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Model\Config\JobsConfig;

/**
 * Reads a bulk update from the tool parameters, checks every attribute and value, and resolves the
 * products it covers. Preview, confirmation card and save all prepare the update the same way.
 */
class UpdatePreparer
{
    public const ACL_SALES = 'Magento_Sales::sales';

    /**
     * Refused before the preview, not after Allow: the admin should not confirm a change that
     * cannot run
     */
    public const JOBS_OFF = 'Background jobs are switched off, so Mago cannot change many products at once. '
        . 'An admin can switch them on under Stores > Configuration > Mago Assistant > General > Background Jobs. '
        . 'Tell the admin this, and do not change the products another way.';

    private const PLAN_ID_LENGTH = 16;

    public function __construct(
        private readonly AttributeValues $attributeValues,
        private readonly ProductSelectorInterface $selector,
        private readonly JobsConfig $jobsConfig,
        private readonly EncryptorInterface $encryptor,
        private readonly Json $json,
        private readonly FileValueReader $fileValueReader,
        private readonly ProductCatalogInterface $catalog,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    /**
     * @param array<string, mixed> $params
     * @param int|null $adminUserId Needed to read a data file; only the admin who attached it may use it
     * @throws BulkUpdateException
     */
    public function prepare(array $params, ?int $adminUserId = null): PreparedUpdate
    {
        if (!$this->jobsConfig->isEnabled()) {
            throw BulkUpdateException::because(self::JOBS_OFF);
        }
        $change = $this->checkedChange(ProductChange::fromParams($params));
        $this->checkSalesAccess($params);
        $fileValues = $change->fileValues === null ? null : $this->readFile($change->fileValues, $adminUserId, $params);
        $selection = ProductSelection::fromParams(
            $fileValues === null ? $params : ['skus' => array_keys($fileValues['values'])] + $params
        );
        $limit = $change->textGeneration === null ? $this->jobsConfig->maxItemsWithoutAi() : $this->jobsConfig->maxItemsWithAi();
        $matchCount = $this->selector->count($selection, $change->storeId);
        $productIds = $matchCount > $limit ? [] : $this->selector->select($selection, $change->storeId, $limit);
        [$itemValues, $unmatched] = $fileValues === null
            ? [[], []]
            : $this->matchFileValues($change->fileValues, $fileValues['values'], $productIds, $matchCount > $limit);

        return new PreparedUpdate(
            $selection,
            $change,
            $productIds,
            $matchCount,
            $limit,
            $this->planId($selection, $change, $productIds, $itemValues),
            $itemValues,
            $unmatched,
            $fileValues['empty_rows'] ?? 0,
            $fileValues['file_name'] ?? ''
        );
    }

    /**
     * Ranking products by sales reads the shop's sales, which needs the same permission as reading
     * them yourself: without it, the preview's sample would show the best sellers to an admin who may
     * not see sales. Inside a job, this is the permission of the admin the job runs as.
     *
     * @param array<string, mixed> $params
     * @throws BulkUpdateException
     */
    private function checkSalesAccess(array $params): void
    {
        if (isset($params['top_sellers']) && !$this->authorization->isAllowed(self::ACL_SALES)) {
            throw BulkUpdateException::because(
                'Selecting products by their sales needs permission to see sales (Sales > Operations), which this admin does not have.'
            );
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array{values: array<string, ?string>, empty_rows: int, file_name: string}
     * @throws BulkUpdateException
     */
    private function readFile(FileValues $spec, ?int $adminUserId, array $params): array
    {
        if ($adminUserId === null) {
            throw BulkUpdateException::because('A data file can only be read for the admin who attached it.');
        }
        if (($params['skus'] ?? []) !== []) {
            throw BulkUpdateException::because('With values_from_file the products come from the file; leave out skus.');
        }

        $read = $this->fileValueReader->read($spec, $adminUserId);
        if ($read['values'] === []) {
            throw BulkUpdateException::because(sprintf('Data file #%d has no rows with both a SKU and a value.', $spec->fileId));
        }

        return $read;
    }

    /**
     * @param array<string, ?string> $valuesBySku
     * @param list<int> $productIds
     * @return array{0: array<int, array<string, ?string>>, 1: list<string>}
     */
    private function matchFileValues(?FileValues $spec, array $valuesBySku, array $productIds, bool $isOverLimit): array
    {
        if ($spec === null || $isOverLimit) {
            return [[], []];
        }

        $lowerValues = array_change_key_case($valuesBySku, CASE_LOWER);
        $itemValues = [];
        $matched = [];
        foreach ($this->catalog->labels($productIds) as $productId => $label) {
            $key = mb_strtolower($label['sku']);
            $matched[$key] = true;
            if (array_key_exists($key, $lowerValues)) {
                $itemValues[$productId] = [$spec->attribute => $lowerValues[$key]];
            }
        }
        $unmatched = array_values(array_filter(
            array_map('strval', array_keys($valuesBySku)),
            static fn (string $sku): bool => !isset($matched[mb_strtolower($sku)])
        ));

        return [$itemValues, $unmatched];
    }

    /**
     * @throws BulkUpdateException
     */
    private function checkedChange(ProductChange $change): ProductChange
    {
        if ($change->priceAdjustment !== null) {
            $this->attributeValues->attribute($change->priceAdjustment->attribute);
        }

        return $change->withValues($this->attributeValues->normalise($change->values));
    }

    /**
     * @param list<int> $productIds
     * @param array<int, array<string, ?string>> $itemValues
     */
    private function planId(ProductSelection $selection, ProductChange $change, array $productIds, array $itemValues): string
    {
        $plan = (string)$this->json->serialize([
            'selection' => $selection->toArray(),
            'change' => $change->toArray(),
            'products' => $productIds,
            'item_values' => $itemValues,
        ]);

        return substr($this->encryptor->hash($plan), 0, self::PLAN_ID_LENGTH);
    }
}
