<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Store\CurrencyRates;

use Magento\Directory\Model\ResourceModel\Currency as CurrencyResource;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\StoreManagerInterface;
use MagoAssistant\Mago\Api\Skill\ActionInterface;
use MagoAssistant\Mago\Service\Privacy\PiiClass;

/**
 * Compares each rate the store converts prices with to the ECB reference rate. Magento keeps no date per
 * rate, so an outdated rate shows as one that deviates from today's reference.
 */
class CompareWithEcbAction implements ActionInterface
{
    private const DEFAULT_THRESHOLD = 1.0;

    public function __construct(
        private readonly EcbRates $ecbRates,
        private readonly StoreManagerInterface $storeManager,
        private readonly CurrencyResource $currencyResource,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    public function getName(): string
    {
        return 'compare_with_ecb';
    }

    public function getDescription(): string
    {
        return 'Compare every currency rate the store uses with the European Central Bank reference rate of the '
            . 'latest working day, and flag the ones that deviate more than threshold_percent or are missing.';
    }

    public function getParameterSchema(): array
    {
        return [
            'threshold_percent' => [
                'type' => 'number',
                'description' => 'Deviation from the ECB rate, in percent, above which a rate is flagged. Default 1.',
            ],
        ];
    }

    public function getAclResource(): ?string
    {
        return null;
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function getInstructions(): string
    {
        return 'ECB rates are reference rates for information, published once a working day, not the rates a '
            . 'bank or payment provider charges. Present the flagged rates first. Magento keeps no date per rate, '
            . 'so call a deviating rate possibly outdated rather than wrong. When scheduled_import is false, '
            . 'mention that the store does not update its rates automatically.';
    }

    public function getFieldClassification(): array
    {
        return array_fill_keys([
            'message',
            'ecb_date',
            'threshold_percent',
            'scheduled_import',
            'flagged_count',
            'rates',
            'base_currency',
            'currency',
            'store_rate',
            'ecb_rate',
            'difference_percent',
            'status',
        ], [PiiClass::PUBLIC]);
    }

    public function execute(array $params, int $adminUserId): array
    {
        $threshold = abs((float)($params['threshold_percent'] ?? self::DEFAULT_THRESHOLD));
        $ecb = $this->ecbRates->latest();
        if ($ecb === null) {
            return ['error' => 'The ECB reference rates could not be fetched right now. Try again later.'];
        }

        $perBase = $this->currenciesPerBase();
        if ($perBase === []) {
            return ['message' => 'Every store view shows prices in its base currency only, so no rates are used.'];
        }

        $rows = [];
        foreach ($perBase as $base => $currencies) {
            $storeRates = $this->currencyResource->getCurrencyRates($base, $currencies);
            foreach ($currencies as $currency) {
                $rows[] = $this->compared($base, $currency, $storeRates[$currency] ?? null, $ecb['rates'], $threshold);
            }
        }
        usort($rows, static fn (array $a, array $b): int => ($a['status'] === 'ok') <=> ($b['status'] === 'ok'));

        return [
            'ecb_date' => $ecb['date'],
            'threshold_percent' => $threshold,
            'scheduled_import' => (bool)$this->scopeConfig->isSetFlag('currency/import/enabled'),
            'flagged_count' => count(array_filter($rows, static fn (array $row): bool => $row['status'] !== 'ok')),
            'rates' => $rows,
        ];
    }

    /**
     * Each base currency the active store views use, with the other currencies they display
     *
     * @return array<string, list<string>>
     */
    private function currenciesPerBase(): array
    {
        $perBase = [];
        foreach ($this->storeManager->getStores() as $store) {
            if (!$store->isActive()) {
                continue;
            }
            $base = (string)$store->getBaseCurrencyCode();
            foreach ((array)$store->getAvailableCurrencyCodes(true) as $code) {
                if ($code !== $base) {
                    $perBase[$base][$code] = $code;
                }
            }
        }

        return array_map('array_values', $perBase);
    }

    /**
     * @param array<string, float> $ecbRates Rates of one euro
     * @return array{base_currency: string, currency: string, store_rate: ?float, ecb_rate: ?float,
     *     difference_percent: ?float, status: string}
     */
    private function compared(
        string $base,
        string $currency,
        mixed $storeRate,
        array $ecbRates,
        float $threshold
    ): array {
        $storeRate = $storeRate !== null && (float)$storeRate > 0 ? (float)$storeRate : null;
        $ecbRate = isset($ecbRates[$base], $ecbRates[$currency]) ? $ecbRates[$currency] / $ecbRates[$base] : null;
        $difference = $storeRate !== null && $ecbRate !== null ? ($storeRate - $ecbRate) / $ecbRate * 100 : null;

        return [
            'base_currency' => $base,
            'currency' => $currency,
            'store_rate' => $storeRate,
            'ecb_rate' => $ecbRate !== null ? round($ecbRate, 6) : null,
            'difference_percent' => $difference !== null ? round($difference, 2) : null,
            'status' => match (true) {
                $ecbRate === null => 'not_published_by_ecb',
                $storeRate === null => 'missing_in_store',
                abs($difference ?? 0.0) > $threshold => 'deviates',
                default => 'ok',
            },
        ];
    }
}
