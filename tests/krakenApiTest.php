<?php

namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }

    function __($message, $file) {
        return $message;
    }

    class eqLogic {}

    class cmd {
        private $logicalId;
        private $unit;
        public $type;
        public $subType;
        public $value;

        public function setLogicalId($id) { $this->logicalId = $id; }
        public function getLogicalId() { return $this->logicalId; }
        public function setUnite($unit) { $this->unit = $unit; }
        public function getUnite() { return $this->unit; }
        public function setType($type) { $this->type = $type; }
        public function setSubType($subType) { $this->subType = $subType; }
        public function event($value) { $this->value = $value; }
        public function __call($method, $args) {
            if ($method !== 'save' && strpos($method, 'set') !== 0) {
                throw new \LogicException('Méthode Jeedom inattendue : ' . $method);
            }
        }
    }

    class log {
        public static $messages = [];

        public static function add($plugin, $level, $message) {
            self::$messages[] = [$plugin, $level, $message];
        }
    }
}

namespace Jeedom\Kraken {
    require_once __DIR__ . '/../core/class/kraken.class.php';

    // Remplace le transport cURL : aucun appel réseau, aucune clé réelle.
    function curl_init($url) {
        $GLOBALS['requestUrl'] = $url;
        return new \stdClass();
    }

    function curl_setopt_array($curl, $options) {
        $GLOBALS['requestOptions'] = $options;
        return true;
    }

    function curl_exec($curl) {
        return $GLOBALS['reply'];
    }

    function curl_getinfo($curl, $option) {
        return $GLOBALS['status'];
    }

    function curl_close($curl) {
    }

    function expect($expected, $actual, $message) {
        if ($expected !== $actual) {
            throw new \LogicException($message . ': ' . var_export($actual, true));
        }
    }

    function getMockBalances($response, $status = 200) {
        $GLOBALS['reply'] = $response;
        $GLOBALS['status'] = $status;
        return Api::getBalances('fake-api-key', base64_encode('fake-secret-for-tests'), '1616492376594');
    }

    expect(
        ['BTC' => '0.00000001', 'EUR' => '1249.0045', 'USDT.F' => '9.00000000'],
        getMockBalances('{"error":[],"result":{"BTC":"0.00000001","EUR":"1249.0045","USDT.F":"9.00000000"}}'),
        'La lecture préserve les décimales et les suffixes'
    );
    expect('https://api.kraken.com/0/private/Balance', $GLOBALS['requestUrl'], 'L’API utilisée est celle des soldes');
    expect(true, $GLOBALS['requestOptions'][CURLOPT_POST], 'La requête signée est un POST');
    expect('{"nonce":1616492376594,"assetVersion":1}', $GLOBALS['requestOptions'][CURLOPT_POSTFIELDS], 'Corps exact signé');
    expect(
        [
            'Content-Type: application/json',
            'API-Key: fake-api-key',
            'API-Sign: 5Ahuv8ZbxRWX29oMs+Pw+1mh74xA8DtuziAhaSXM930npSYh+iXAuCL8YMYt61Dt2sFowsbbJoioWL/SD5d3dw==',
        ],
        $GLOBALS['requestOptions'][CURLOPT_HTTPHEADER],
        'Signature de référence avec une clé fictive'
    );
    expect([], getMockBalances('{"error":[],"result":{}}'), 'Un portefeuille vide est un relevé valide');

    $failures = [
        // Erreur HTTP, même si le corps ressemble à un relevé valide.
        ['{"error":[],"result":{}}', 503, 0, '503'],
        ['{"error":["EAPI:Invalid key"],"result":{}}', 200, Api::INVALID_CREDENTIALS, 'refusé'],
        ['{"error":["EGeneral:Permission denied"]}', 200, 0, 'Query Funds'],
        ['{"error":[],"result":{"BTC":"0.3","EUR":"inconnu"}}', 200, 0, 'invalide'],
        ['{"error":[]}', 200, 0, 'liste de soldes'],
    ];
    foreach ($failures as [$response, $status, $code, $message]) {
        try {
            getMockBalances($response, $status);
            throw new \LogicException('Un échec ne doit jamais être interprété comme un portefeuille vide.');
        } catch (\RuntimeException $e) {
            expect($code, $e->getCode(), 'Code de l’erreur');
            expect(true, strpos($e->getMessage(), $message) !== false, 'Message de l’erreur');
        }
    }

    $GLOBALS['status'] = 200;
    $GLOBALS['reply'] = '{"error":[],"result":{"BTC/EUR":{"c":"25000"}}}';
    try {
        Market::valueHoldings(['BTC' => '0.5'], 'EUR');
        throw new \LogicException('Un ticker mal formé ne doit pas produire de valorisation.');
    } catch (\RuntimeException $e) {
        expect(true, strpos($e->getMessage(), 'aucun cours valide') !== false, 'Cours invalides signalés');
    }

    $GLOBALS['reply'] = json_encode(['error' => [], 'result' => [
        'BTC/EUR' => ['c' => ['24000', '1']],
        'BTC/USD' => ['c' => ['26000', '1']],
        'ETH/USD' => ['c' => ['1600', '1']],
        'EUR/USD' => ['c' => ['1.25', '1']],
        'USD/JPY' => ['c' => ['150', '1']],
        'ZERO/EUR' => ['c' => ['0', '1']],
    ]]);
    $holdings = ['BTC' => '0.5', 'BTC.F' => '0.125', 'ETH.B' => '0.25', 'USD' => '100', 'BTC2' => '0', 'ZERO' => '3'];
    expect(
        [['BTC' => 15000.0, 'ETH' => 320.0], ['ZERO' => true]],
        Market::valueHoldings($holdings, 'EUR'),
        'Paire directe préférée, conversion USD/EUR inversée, Earn regroupé et cours manquant signalé'
    );
    expect(
        [['BTC' => 2437500.0, 'ETH' => 60000.0], ['ZERO' => true]],
        Market::valueHoldings($holdings, 'JPY'),
        'La devise choisie change réellement les valeurs numériques'
    );
    expect('https://api.kraken.com/0/public/Ticker?assetVersion=1', $GLOBALS['requestUrl'], 'Endpoint public de valorisation');
    expect(false, isset($GLOBALS['requestOptions'][CURLOPT_HTTPHEADER]), 'Aucun identifiant envoyé à l’API publique');
    expect([[], []], Market::valueHoldings(['EUR' => '25', 'BTC' => '0'], 'EUR'), 'Aucune crypto détenue');

    $equipment = new class extends \kraken {
        public $enabled = false;
        public $config = [];
        public $refreshCount = 0;
        public $failure = null;
        public $commands = [];

        public function getId() { return 1; }
        public function getIsEnable() { return $this->enabled; }
        public function getConfiguration($key) { return $this->config[$key] ?? ''; }
        public function getHumanName() { return 'Kraken Test'; }
        public function getCmd($type, $id = null) { return $id === null ? $this->commands : ($this->commands[$id] ?? null); }

        public function checkAndUpdateCmd($cmd, $value) {
            $this->commands[$cmd->getLogicalId()] = $cmd;
            $cmd->event($value);
        }

        public function refresh(): void {
            $this->refreshCount++;
            if ($this->failure !== null) {
                throw $this->failure;
            }
        }
    };

    $equipment->config = ['walletCredentials' => 'crypt:fake-credentials'];
    $equipment->postAjax();
    expect(0, $equipment->refreshCount, 'Un équipement désactivé n’est pas actualisé');
    $equipment->enabled = true;
    $equipment->postAjax();
    expect(1, $equipment->refreshCount, 'Un portefeuille actif et configuré est actualisé à la sauvegarde');
    $equipment->config = [];
    $equipment->postAjax();
    expect(1, $equipment->refreshCount, 'Un portefeuille sans identifiants n’est pas actualisé');
    $equipment->config = ['equipmentType' => 'valuation', 'walletId' => '42', 'quoteCurrency' => 'EUR'];
    $equipment->postAjax();
    expect(2, $equipment->refreshCount, 'Une valorisation utilise son portefeuille source, sans clé propre');

    $equipment->failure = new \RuntimeException('Kraken indisponible');
    try {
        $equipment->postAjax();
        throw new \LogicException('Un échec d’actualisation à la sauvegarde doit être signalé.');
    } catch (\RuntimeException $e) {
        expect('Équipement sauvegardé, mais l’actualisation a échoué : Kraken indisponible', $e->getMessage(), 'Distinction entre sauvegarde et actualisation');
        expect([['kraken', 'error', 'Kraken Test : ' . $e->getMessage()]], \log::$messages, 'Échec consigné dans le journal');
    }

    $refreshValuation = new \ReflectionMethod(\kraken::class, 'refreshValuation');
    if (PHP_VERSION_ID < 80100) {
        $refreshValuation->setAccessible(true);
    }
    $refreshValuation->invoke($equipment, $holdings);
    expect(null, $equipment->getCmd('info', 'valuation_total'), 'Pas de total partiel au premier relevé');

    unset($holdings['ZERO']);
    $refreshValuation->invoke($equipment, $holdings);
    $total = $equipment->getCmd('info', 'valuation_total');
    expect(
        ['info', 'numeric', 'EUR', 15320.0],
        [$total->type, $total->subType, $total->getUnite(), $total->value],
        'Le total est une commande numérique qui additionne les valeurs des cryptos, hors soldes en devises'
    );

    $equipment->config['quoteCurrency'] = 'JPY';
    $refreshValuation->invoke($equipment, ['BTC' => '1', 'ZERO' => '3']);
    expect(['EUR', 15320.0], [$total->getUnite(), $total->value], 'Un relevé incomplet n’écrase pas le dernier total ni son unité');
    $refreshValuation->invoke($equipment, ['EUR' => '25']);
    expect(['JPY', 0], [$total->getUnite(), $total->value], 'Un relevé sans crypto remet le total à zéro dans la devise choisie');

    echo "Tests Kraken OK.\n";
}
