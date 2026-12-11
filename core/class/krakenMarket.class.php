<?php

namespace Jeedom\Kraken;

final class Market
{
    public const CURRENCIES = ['EUR', 'USD', 'GBP', 'CAD', 'AUD', 'CHF', 'JPY'];
    private const BRIDGES = ['USD', 'EUR', 'BTC', 'ETH', 'USDT', 'USDC'];

    public static function valueHoldings(array $balances, string $currency): array
    {
        $holdings = [];
        $fiat = array_merge(self::CURRENCIES, ['AED', 'BRL']);
        foreach ($balances as $asset => $amount) {
            $underlying = preg_replace('/\.(?:B|F|M|S)\z/', '', (string) $asset);
            if ((float) $amount != 0.0 && !in_array($underlying, $fiat, true)) {
                $holdings[$underlying] = ($holdings[$underlying] ?? 0.0) + (float) $amount;
            }
        }
        $holdings = array_filter($holdings, static function (float $amount): bool {
            return $amount != 0.0;
        });
        if ($holdings === []) {
            return [[], []];
        }

        $rates = self::ratesIn($currency, Api::getPrices());
        $values = [];
        $unpriced = [];
        foreach ($holdings as $asset => $amount) {
            if (isset($rates[$asset])) {
                $value = $amount * $rates[$asset];
                if (is_finite($value)) {
                    $values[$asset] = $value;
                    continue;
                }
            }
            $unpriced[$asset] = true;
        }
        return [$values, $unpriced];
    }

    private static function ratesIn(string $currency, array $prices): array
    {
        $markets = [];
        foreach ($prices as $pair => $price) {
            [$base, $quote] = explode('/', $pair);
            $markets[$quote][$base] = $price;
            $markets[$base][$quote] ??= 1 / $price;
        }

        // Partir de la devise cible privilégie les paires directes, puis les chemins les plus courts.
        $rates = [$currency => 1.0];
        $frontier = [$currency];
        for ($hop = 0; $hop < 3 && $frontier !== []; $hop++) {
            $next = [];
            foreach ($frontier as $from) {
                foreach ($markets[$from] ?? [] as $asset => $price) {
                    if (!isset($rates[$asset])) {
                        $rates[$asset] = $rates[$from] * $price;
                        $next[] = $asset;
                    }
                }
            }
            $frontier = array_values(array_intersect(self::BRIDGES, $next));
        }
        return $rates;
    }
}
