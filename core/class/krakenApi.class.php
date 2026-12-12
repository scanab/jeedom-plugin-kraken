<?php

namespace Jeedom\Kraken;

use RuntimeException;
use stdClass;

require_once __DIR__ . '/krakenWebSocket.class.php';

final class Api
{
    private const BALANCE_PATH = '/0/private/Balance';
    private const WEBSOCKET_TOKEN_PATH = '/0/private/GetWebSocketsToken';
    private const LEDGER_PATH = '/0/private/Ledgers';
    private const TRADE_HISTORY_PATH = '/0/private/TradesHistory';
    public const INVALID_CREDENTIALS = 401;
    public const RATE_LIMITED = 429;
    private static $lastHistoricalTradeRequestAt = 0.0;
    private static $historicalTradeRates = [];
    private static $historicalChartPrices = [];
    private static $euroChartSymbols = [];

    public static function decodeSecret(string $apiKey, string $apiSecret): string
    {
        $secret = base64_decode($apiSecret, true);
        if (!preg_match('/\A[A-Za-z0-9+\/=_-]+\z/', $apiKey) || $secret === false || $secret === '') {
            throw new RuntimeException(__('Clé API ou secret Kraken de format invalide.', __FILE__));
        }
        return $secret;
    }

    /** @return array<string, string> Soldes décimaux, par symbole Kraken. */
    public static function getBalances(string $apiKey, string $apiSecret, string $nonce): array
    {
        $secret = self::decodeSecret($apiKey, $apiSecret);
        $body = '{"nonce":' . $nonce . ',"assetVersion":1}';
        $result = self::request(self::BALANCE_PATH, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'API-Key: ' . $apiKey,
                'API-Sign: ' . self::sign(self::BALANCE_PATH, $nonce, $body, $secret),
            ],
        ], __('La clé Kraken doit autoriser « Interroger les fonds » (Query Funds).', __FILE__))->result ?? null;
        if (!$result instanceof stdClass) {
            throw new RuntimeException(__('La réponse Kraken ne contient pas de liste de soldes valide.', __FILE__));
        }

        $balances = [];
        foreach ($result as $asset => $amount) {
            if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,31}\z/', $asset)
                || !is_string($amount) || !preg_match('/\A-?[0-9]+(?:\.[0-9]+)?\z/', $amount)
                || !is_finite((float) $amount)) {
                throw new RuntimeException(__('Un actif ou un solde Kraken est invalide.', __FILE__));
            }
            $balances[$asset] = $amount;
        }
        return $balances;
    }

    /** @return array<string, string> Solde total par actif, agrégé par Kraken entre Spot et Earn. */
    public static function getWalletBalances(string $apiKey, string $apiSecret, string $nonce): array
    {
        $secret = self::decodeSecret($apiKey, $apiSecret);
        // Le nonce doit rester un entier JSON, même sur un système PHP 32 bits.
        $body = '{"nonce":' . $nonce . '}';
        $result = self::request(self::WEBSOCKET_TOKEN_PATH, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'API-Key: ' . $apiKey,
                'API-Sign: ' . self::sign(self::WEBSOCKET_TOKEN_PATH, $nonce, $body, $secret),
            ],
        ], __('Activez « Interface WebSocket » (WebSocket interface - On) sur la clé Kraken.', __FILE__))->result ?? null;
        if (!$result instanceof stdClass || !isset($result->token)
            || !is_string($result->token) || $result->token === '') {
            throw new RuntimeException(__('Kraken n’a pas fourni de jeton WebSocket valide.', __FILE__));
        }
        return WebSocketBalances::get($result->token);
    }

    private static function sign(string $path, string $nonce, string $body, string $secret): string
    {
        $digest = hash('sha256', $nonce . $body, true);
        return base64_encode(hash_hmac('sha512', $path . $digest, $secret, true));
    }

    /** @return array{array<string, stdClass>, ?string} */
    public static function getLedgerPage(string $apiKey, string $apiSecret, string $nonce, ?string $cursor): array
    {
        $body = '{"nonce":' . $nonce . ',"with_cursor":true'
            . ($cursor === null ? '' : ',"cursor":' . json_encode($cursor, JSON_THROW_ON_ERROR)) . '}';
        $result = self::request(self::LEDGER_PATH, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'API-Key: ' . $apiKey,
                'API-Sign: ' . self::sign(self::LEDGER_PATH, $nonce, $body, self::decodeSecret($apiKey, $apiSecret)),
            ],
        ], __('Activez « Interroger les écritures du registre » (Query ledger entries) sur la clé Kraken.', __FILE__))->result ?? null;
        $next = $result->cursor->next ?? null;
        if (!(($result->ledger ?? null) instanceof stdClass)
            || (isset($result->cursor) && !($result->cursor instanceof stdClass))
            || ($next !== null && (!is_string($next) || $next === ''))) {
            throw new RuntimeException(__('Page du registre Kraken invalide.', __FILE__));
        }
        return [(array) $result->ledger, $next];
    }

    /** @return array{array<string, stdClass>, ?string} */
    public static function getMarginTradePage(string $apiKey, string $apiSecret, string $nonce, ?string $cursor): array
    {
        if (!preg_match('/\A[0-9]+\z/', $nonce)) {
            throw new RuntimeException(__('Nonce Kraken invalide.', __FILE__));
        }
        $body = '{"nonce":' . $nonce . ',"type":"all","trades":true,"consolidate_taker":false,'
            . '"ledgers":true,"limit":100,"with_cursor":true'
            . ($cursor === null ? '' : ',"cursor":' . json_encode($cursor, JSON_THROW_ON_ERROR)) . '}';
        $result = self::request(self::TRADE_HISTORY_PATH, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'API-Key: ' . $apiKey,
                'API-Sign: ' . self::sign(self::TRADE_HISTORY_PATH, $nonce, $body, self::decodeSecret($apiKey, $apiSecret)),
            ],
        ], __('Activez « Interroger les ordres et transactions clôturés » (Query closed orders & trades) sur la clé Kraken.', __FILE__))->result ?? null;
        $next = $result->cursor->next ?? null;
        if (!(($result->trades ?? null) instanceof stdClass)
            || (isset($result->cursor) && !($result->cursor instanceof stdClass))
            || ($next !== null && (!is_string($next) || $next === ''))) {
            throw new RuntimeException(__('Historique des transactions Kraken invalide.', __FILE__));
        }
        foreach ($result->trades as $id => $trade) {
            if (!is_string($id) || $id === '' || !$trade instanceof stdClass) {
                throw new RuntimeException(__('Une transaction de l’historique Kraken est invalide.', __FILE__));
            }
        }
        return [(array) $result->trades, $next];
    }

    /** @return array<string, array{base:string,quote:string}> */
    public static function getTradePairAssets(): array
    {
        $result = self::request('/0/public/AssetPairs', [
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 4,
        ])->result ?? null;
        if (!$result instanceof stdClass) {
            throw new RuntimeException(__('La liste des marchés Kraken est invalide.', __FILE__));
        }
        $pairs = [];
        foreach ($result as $pair => $data) {
            if (!$data instanceof stdClass) {
                continue;
            }
            if (!is_string($data->base ?? null) || !is_string($data->quote ?? null)) {
                continue;
            }
            $assets = ['base' => $data->base, 'quote' => $data->quote];
            $pairs[$pair] = $assets;
            if (is_string($data->altname ?? null)) {
                $pairs[$data->altname] = $assets;
            }
        }
        return $pairs;
    }

    public static function getEuroPairs(): array
    {
        $result = self::request('/0/public/AssetPairs', [CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 4])->result ?? null;
        self::$lastHistoricalTradeRequestAt = microtime(true);
        if (!$result instanceof stdClass) {
            throw new RuntimeException(__('La liste des marchés Kraken est invalide.', __FILE__));
        }
        $pairs = [];
        foreach ($result as $pair => $data) {
            if (($data->aclass_base ?? null) === 'currency' && in_array($data->quote ?? null, ['EUR', 'ZEUR'], true)
                && is_string($data->base ?? null)) {
                $pairs[$data->base] = $pair;
                $aliases = explode('/', (string) ($data->wsname ?? ''), 2);
                if (count($aliases) === 2) {
                    $pairs[$aliases[0]] = $pair;
                    $chartSymbol = $aliases[0] === 'XBT' ? 'BTC' : $aliases[0];
                    self::$euroChartSymbols[$data->base] = $chartSymbol;
                    self::$euroChartSymbols[$aliases[0]] = $chartSymbol;
                    self::$euroChartSymbols[$chartSymbol] = $chartSymbol;
                    if ($aliases[0] === 'XBT') {
                        $pairs['BTC'] = $pair;
                    }
                }
            }
        }
        return $pairs;
    }

    public static function getEuroRateAt(string $pair, float $time, int $lookback = 60): ?float
    {
        $cacheKey = $pair . ':' . sprintf('%.6f', $time) . ':' . $lookback;
        if (array_key_exists($cacheKey, self::$historicalTradeRates)) {
            return self::$historicalTradeRates[$cacheKey];
        }
        $earliest = $time - $lookback;
        $since = (int) max(0, floor($earliest)) . '000000000';
        $wait = 1.1 - (microtime(true) - self::$lastHistoricalTradeRequestAt);
        if ($wait > 0) {
            usleep((int) ceil($wait * 1000000));
        }
        try {
            $result = self::request('/0/public/Trades?' . http_build_query([
                'pair' => $pair, 'since' => $since, 'count' => 1000,
            ]), [CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 4])->result ?? null;
            self::$lastHistoricalTradeRequestAt = microtime(true);
        } catch (RuntimeException $e) {
            self::$lastHistoricalTradeRequestAt = microtime(true);
            if ($e->getCode() !== self::RATE_LIMITED) {
                throw $e;
            }
            \log::add('kraken', 'debug', __('Bilan fiscal : limite Kraken sur les cours, nouvelle tentative dans 5 s.', __FILE__));
            sleep(5);
            $result = self::request('/0/public/Trades?' . http_build_query([
                'pair' => $pair, 'since' => $since, 'count' => 1000,
            ]), [CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 4])->result ?? null;
            self::$lastHistoricalTradeRequestAt = microtime(true);
        }
        $trades = $result->{$pair} ?? null;
        if (!is_array($trades)) {
            throw new RuntimeException(__('Les transactions publiques Kraken sont invalides.', __FILE__));
        }
        $rate = null;
        $lastTime = 0.0;
        foreach ($trades as $trade) {
            if (!is_array($trade) || !is_numeric($trade[2] ?? null) || !is_finite((float) $trade[2]) || !is_numeric($trade[0] ?? null)
                || !is_finite((float) $trade[0]) || (float) $trade[0] <= 0 || (float) $trade[2] < $lastTime) {
                throw new RuntimeException(__('Un cours historique Kraken est invalide.', __FILE__));
            }
            $lastTime = (float) $trade[2];
            if ($lastTime > $time) {
                return self::$historicalTradeRates[$cacheKey] = $rate;
            }
            if ($lastTime >= $earliest) {
                $rate = (float) $trade[0];
            }
        }
        return self::$historicalTradeRates[$cacheKey] = (count($trades) < 1000 ? $rate : null);
    }

    public static function getChartEuroRateAt(string $asset, float $time): ?float
    {
        $symbol = self::$euroChartSymbols[$asset] ?? strtoupper($asset);
        if (!isset(self::$historicalChartPrices[$symbol])) {
            $wait = 1.1 - (microtime(true) - self::$lastHistoricalTradeRequestAt);
            if ($wait > 0) {
                usleep((int) ceil($wait * 1000000));
            }
            try {
                $body = self::requestBody(
                    'https://iapi.kraken.com/api/internal/markets/all/market-charts?' . http_build_query([
                        'timeframe' => 'all',
                        'quote_symbol' => 'EUR',
                        'symbol' => $symbol,
                    ]),
                    [
                        CURLOPT_CONNECTTIMEOUT => 3,
                        CURLOPT_TIMEOUT => 8,
                        CURLOPT_HTTPHEADER => [
                            'Accept: application/json',
                            'Origin: https://www.kraken.com',
                            'Referer: https://www.kraken.com/',
                            'User-Agent: Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
                        ],
                    ]
                );
            } finally {
                self::$lastHistoricalTradeRequestAt = microtime(true);
            }
            try {
                $response = json_decode($body, false, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new RuntimeException(__('Réponse de graphique historique Kraken invalide.', __FILE__), 0, $e);
            }
            $series = $response->result->data->{$symbol} ?? null;
            if (!is_object($series) || !is_array($series->timestamp ?? null) || !is_array($series->price ?? null)
                || $series->timestamp === [] || count($series->timestamp) !== count($series->price)) {
                throw new RuntimeException(__('Série de cours historiques Kraken invalide.', __FILE__));
            }
            $timestamps = [];
            $prices = [];
            $previousTimestamp = -1.0;
            foreach ($series->timestamp as $index => $timestamp) {
                $timeInMilliseconds = is_numeric($timestamp) ? (float) $timestamp : NAN;
                $price = is_numeric($series->price[$index]) ? (float) $series->price[$index] : NAN;
                if (!is_finite($timeInMilliseconds) || $timeInMilliseconds <= $previousTimestamp
                    || !is_finite($price) || $price <= 0) {
                    throw new RuntimeException(__('Un point du graphique historique Kraken est invalide.', __FILE__));
                }
                $timestamps[] = $timeInMilliseconds / 1000;
                $prices[] = $price;
                $previousTimestamp = $timeInMilliseconds;
            }
            self::$historicalChartPrices[$symbol] = ['timestamps' => $timestamps, 'prices' => $prices];
        }

        $series = self::$historicalChartPrices[$symbol];
        $low = 0;
        $high = count($series['timestamps']) - 1;
        $index = -1;
        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            if ($series['timestamps'][$middle] <= $time) {
                $index = $middle;
                $low = $middle + 1;
            } else {
                $high = $middle - 1;
            }
        }
        if ($index < 0 || $time - $series['timestamps'][$index] > 172800) {
            return null;
        }
        return $series['prices'][$index];
    }

    /** @return array<string, float> Dernier cours par paire, avec les symboles publics Kraken. */
    public static function getPrices(): array
    {
        static $prices = null;
        if ($prices !== null) {
            return $prices;
        }

        $result = self::request('/0/public/Ticker?assetVersion=1')->result ?? null;
        if (!$result instanceof stdClass) {
            throw new RuntimeException(__('La réponse Kraken ne contient pas de liste de cours valide.', __FILE__));
        }
        $quotes = [];
        foreach ($result as $pair => $ticker) {
            if (!is_object($ticker) || !isset($ticker->c) || !is_array($ticker->c)) {
                continue;
            }
            $price = $ticker->c[0] ?? null;
            if (preg_match('/\A[A-Za-z0-9._-]+\/[A-Za-z0-9._-]+\z/', $pair)
                && is_numeric($price) && is_finite((float) $price) && (float) $price > 0) {
                $quotes[$pair] = (float) $price;
            }
        }
        if ($quotes === []) {
            throw new RuntimeException(__('Kraken n’a fourni aucun cours valide.', __FILE__));
        }
        return $prices = $quotes;
    }

    private static function request(string $path, array $options = [], string $permissionMessage = ''): stdClass
    {
        return self::readResponse(self::requestBody('https://api.kraken.com' . $path, $options), $permissionMessage);
    }

    public static function getStatusComponents(): array
    {
        $data = json_decode(self::requestBody('https://status.kraken.com/api/v2/components.json', [
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 5,
        ]));
        if (!is_array($data->components ?? null)) {
            throw new RuntimeException(__('La liste des composants Kraken est invalide.', __FILE__));
        }
        return $data->components;
    }

    private static function requestBody(string $url, array $options): string
    {
        if (!extension_loaded('curl')) {
            throw new RuntimeException(__('L’extension PHP cURL est requise.', __FILE__));
        }
        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException(__('Impossible d’initialiser la connexion à Kraken.', __FILE__));
        }
        try {
            if (!curl_setopt_array($curl, $options + [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 10,
            ])) {
                throw new RuntimeException(__('Impossible de configurer la connexion à Kraken.', __FILE__));
            }
            $response = curl_exec($curl);
            if ($response === false) {
                throw new RuntimeException(__('Connexion à Kraken impossible, erreur cURL :', __FILE__) . ' ' . curl_errno($curl));
            }
            $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            if ($status !== 200) {
                throw new RuntimeException(__('Kraken a répondu avec le statut HTTP :', __FILE__) . ' ' . $status);
            }
            return $response;
        } finally {
            curl_close($curl);
        }
    }

    private static function readResponse(string $response, string $permissionMessage): stdClass
    {
        $data = json_decode($response);
        if (!is_object($data) || !isset($data->error) || !is_array($data->error)) {
            throw new RuntimeException(__('Réponse Kraken invalide.', __FILE__));
        }
        if ($data->error !== []) {
            if (in_array('EAPI:Invalid key', $data->error, true) || in_array('EAPI:Invalid signature', $data->error, true)) {
                throw new RuntimeException(__('Clé API ou secret refusé par Kraken. Vérifiez les identifiants, puis relancez l’actualisation.', __FILE__), self::INVALID_CREDENTIALS);
            }
            if (in_array('EGeneral:Permission denied', $data->error, true)) {
                throw new RuntimeException($permissionMessage !== ''
                    ? $permissionMessage
                    : __('Kraken a refusé la requête faute de permissions.', __FILE__));
            }
            if (in_array('EAPI:Invalid nonce', $data->error, true)) {
                throw new RuntimeException(__('Nonce refusé par Kraken. Vérifiez l’horloge de Jeedom et utilisez une clé dédiée.', __FILE__));
            }
            if (in_array('EAPI:Rate limit exceeded', $data->error, true)) {
                throw new RuntimeException(__('La limite de requêtes privées Kraken est atteinte pour cette clé.', __FILE__), self::RATE_LIMITED);
            }
            if (in_array('EGeneral:Too many requests', $data->error, true)
                || in_array('EGeneral:Rate limit exceeded', $data->error, true)) {
                throw new RuntimeException(__('La limite de requêtes publiques Kraken est atteinte pour cette adresse IP.', __FILE__), self::RATE_LIMITED);
            }
            if (in_array('EGeneral:Temporary lockout', $data->error, true)) {
                throw new RuntimeException(__('Kraken a temporairement bloqué les requêtes API depuis cette adresse IP.', __FILE__));
            }
            throw new RuntimeException(__('Kraken a refusé la requête.', __FILE__));
        }
        return $data;
    }
}
