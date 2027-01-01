<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Store\CurrencyRates;

use Magento\Framework\HTTP\AsyncClient\Request;
use Magento\Framework\HTTP\AsyncClientInterface;
use MagoAssistant\Mago\Service\Error\ErrorReporter;

/**
 * The euro foreign exchange reference rates the ECB publishes once every working day, around 16:00 CET.
 * Only the public feed is fetched: nothing of the store is sent.
 */
class EcbRates
{
    public const FEED_URL = 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml';
    private const USER_AGENT = 'MagoAssistant-Mago';

    public function __construct(
        private readonly AsyncClientInterface $httpClient,
        private readonly ErrorReporter $errorReporter
    ) {
    }

    /**
     * The rates of one euro, keyed by currency code and including EUR itself, with the day they are for.
     * Null when the feed cannot be fetched or read.
     *
     * @return array{date: string, rates: array<string, float>}|null
     */
    public function latest(): ?array
    {
        try {
            $response = $this->httpClient->request(
                new Request(self::FEED_URL, Request::METHOD_GET, ['User-Agent' => self::USER_AGENT], null)
            )->get();
        } catch (\Throwable $e) {
            $this->errorReporter->log('EcbRates', $e);
            return null;
        }

        return $response->getStatusCode() === 200 ? $this->parse($response->getBody()) : null;
    }

    /**
     * @return array{date: string, rates: array<string, float>}|null
     */
    public function parse(string $xml): ?array
    {
        $previous = libxml_use_internal_errors(true);
        $document = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET);
        libxml_use_internal_errors($previous);
        if ($document === false) {
            return null;
        }

        $rates = ['EUR' => 1.0];
        $date = '';
        foreach ($document->xpath('//*[@time]') ?: [] as $day) {
            $date = (string)$day['time'];
        }
        foreach ($document->xpath('//*[@currency][@rate]') ?: [] as $cube) {
            $rate = (float)$cube['rate'];
            if ($rate > 0) {
                $rates[strtoupper((string)$cube['currency'])] = $rate;
            }
        }

        $isDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1;

        return !$isDate || count($rates) === 1 ? null : ['date' => $date, 'rates' => $rates];
    }
}
