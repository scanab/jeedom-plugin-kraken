<?php

namespace Jeedom\Kraken;

final class Market
{
    public static function underlyingAsset(string $asset): string
    {
        return preg_replace('/\.(?:B|F|M|S)\z/', '', $asset);
    }

    private static function holdings(array $balances): array
    {
        $holdings = [];
        foreach ($balances as $asset => $amount) {
            $underlying = self::underlyingAsset((string) $asset);
            if ((float) $amount != 0.0) {
                $holdings[$underlying] = ($holdings[$underlying] ?? 0.0) + (float) $amount;
            }
        }
        return array_filter($holdings, static function (float $amount): bool {
            return $amount != 0.0;
        });
    }

    public static function quoteCurrencies(array $balances): array
    {
        $holdings = self::holdings($balances);
        if ($holdings === []) {
            return [];
        }
        $quotes = [];
        foreach (array_keys(Api::getPrices()) as $pair) {
            [$base, $quote] = explode('/', $pair);
            if (isset($holdings[$base]) || isset($holdings[$quote])) {
                $quotes[$base] = $quotes[$quote] = true;
            }
        }
        $symbols = array_keys($quotes);
        sort($symbols, SORT_STRING);
        return array_map('strval', $symbols);
    }

    public static function valueHoldings(array $balances, string $currency): array
    {
        $holdings = self::holdings($balances);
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

    public static function marketCurrencies(): array
    {
        $symbols = [];
        foreach (array_keys(Api::getPrices()) as $pair) {
            [$base, $quote] = explode('/', $pair);
            $symbols[$base] = $symbols[$quote] = true;
        }
        return array_map('strval', array_keys($symbols));
    }

    public static function marketPrices(string $currency): array
    {
        $rates = self::ratesIn($currency, Api::getPrices());
        unset($rates[$currency]);
        return array_filter($rates, static function (float $rate): bool {
            return is_finite($rate) && $rate > 0;
        });
    }

    private static function ratesIn(string $currency, array $prices): array
    {
        $markets = [];
        foreach ($prices as $pair => $price) {
            [$base, $quote] = explode('/', $pair);
            $markets[$quote][$base] = $price;
            $markets[$base][$quote] ??= 1 / $price;
        }
        if (!isset($markets[$currency])) {
            throw new \RuntimeException(__('Kraken ne fournit aucun marché pour cette unité de valorisation.', __FILE__));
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
            $frontier = $next;
        }
        return $rates;
    }
}
