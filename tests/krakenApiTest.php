<?php

namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }

    function __($message, $file) {
        return $message;
    }

    function isConnect() { return $GLOBALS['panelConnected']; }
    function init($name, $default = '') { return $GLOBALS['panelParams'][$name] ?? $default; }
    function include_file($folder, $name, $type, $plugin = '') {
        $prefix = $plugin === '' ? '' : 'plugins/' . $plugin . '/';
        echo '<script src="core/php/getResource.php?file=' . $prefix . $folder . '/' . $type . '/' . $name . '.' . $type . '"></script>';
    }

    class config {
        public static $panelEnabled;
        public static function byKey($key, $plugin, $default) {
            return self::$panelEnabled ?? $default;
        }
    }

    function getTemplate($folder, $version, $name, $plugin = '') {
        if ($plugin === '' && $folder === 'core' && $name === 'eqLogic') {
            if ($version === 'mobile') {
                return '<div class="eqLogic eqLogic-widget #class#" data-eqLogic_uid="#uid#">'
                    . '<span class="cmd refresh" data-cmd_id="#refresh_id#"></span><center>'
                    . '<span class="widget-name">#name_display#</span><div style="padding: 5px;">#cmd#</div>'
                    . '</center>#divGraphInfo#</div>';
            }
            return '<div class="eqLogic eqLogic-widget #eqLogic_class# #class#" data-eqLogic_uid="#uid#">'
                . '<div class="widget-name">#name_display#<span class="cmd refresh" data-cmd_id="#refresh_id#"></span></div>'
                . '<div class="cmds">#cmd#</div>#divGraphInfo#</div>';
        }
        return $plugin === 'kraken'
            ? file_get_contents(__DIR__ . '/../core/template/' . $version . '/' . $name . '.html')
            : '';
    }

    function template_replace($replace, $template) {
        return str_replace(array_keys($replace), array_values($replace), $template);
    }

    class eqLogic {
        public static $equipments = [];

        public static function byType($type, $onlyEnabled = false) {
            return array_filter(self::$equipments, static function ($equipment) use ($onlyEnabled) {
                return !$onlyEnabled || $equipment->getIsEnable();
            });
        }

        public static function byId($id) {
            return self::$equipments[$id] ?? null;
        }

        public function toHtml($_version = 'dashboard') {
            return '<div class="cmds">Commandes standard</div>';
        }

        public function preToHtml($_version = 'dashboard') {
            return [
                '#version#' => $_version, '#uid#' => 'eqLogic1_preview', '#width#' => '230px', '#height#' => 'auto',
                '#style#' => '', '#refresh_id#' => '12', '#name_display#' => 'Kraken Test',
            ];
        }

        public function postToHtml($_version, $_html) {
            return $_html;
        }

        public function save() {}
    }

    class jeedom {
        public static $tmpFolder;
        public static function getTmpFolder($plugin) { return self::$tmpFolder; }
        public static function versionAlias($version) { return $version; }
    }

    class utils {
        public static function decrypt($value) { return substr($value, 6); }
    }

    class cache {
        public static $values = [];
        private $key;
        public static function set($key, $value, $lifetime = 0) { self::$values[$key] = $value; }
        public static function byKey($key) { $cache = new self(); $cache->key = $key; return $cache; }
        public function getValue($default = '') { return self::$values[$this->key] ?? $default; }
    }

    class history {
        public static $removed = [];
        public static function removes($cmdId, $startTime = null, $endTime = null) {
            self::$removed[] = $cmdId;
            unset(DB::$archive[$cmdId]);
        }
    }

    class DB {
        public static $archive = [];
        public static function beginTransaction() {}
        public static function commit() {}
        public static function rollBack() {}
        public static function Prepare($query, $params) {
            if (strpos($query, 'REPLACE INTO historyArch ') !== 0) {
                throw new \LogicException('Table d’historique inattendue : ' . $query);
            }
            self::$archive[$params['cmd_id']][$params['datetime']] = $params['value'];
        }
    }

    class cron {
        public static $tasks = [];
        public static $failRun = false;
        public $options;
        public $removed = false;
        public $halted = false;
        public $failRemove = false;
        private $class;
        private $function;
        private $id;
        public function setClass($class) { $this->class = $class; }
        public function setFunction($function) { $this->function = $function; }
        public function setOption($options) { $this->options = $options; }
        public function setEnable($enable) {}
        public function setOnce($once) {}
        public function setTimeout($timeout) {}
        public function setSchedule($schedule) {}
        public static function convertDateToCron($time) { return date('i H d m', $time) . ' *'; }
        public function save() { self::$tasks[] = $this; $this->id = count(self::$tasks); }
        public function getId() { return $this->id; }
        public function run() {
            $code = '$handle = fopen($argv[1], "c");'
                . 'if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) exit(1);'
                . 'fclose($handle);';
            $output = [];
            $exitCode = 0;
            exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' -- '
                . escapeshellarg(jeedom::$tmpFolder . '/tax-job-' . $this->options['walletId'] . '.lock'), $output, $exitCode);
            Jeedom\Kraken\expect(0, $exitCode,
                'Le processus PHP lancé ne doit pas hériter du verrou que la tâche va reprendre');
            if (self::$failRun) throw new \RuntimeException('Échec du lancement de la tâche Jeedom.');
        }
        public static function searchClassAndFunction($class, $function) {
            return array_filter(self::$tasks, static function ($task) use ($class, $function) {
                return !$task->removed && $task->class === $class && $task->function === $function;
            });
        }
        public function remove($halt = true) {
            if ($this->failRemove) throw new \RuntimeException('Impossible d’arrêter la tâche de test.');
            $this->removed = true;
            $this->halted = $halt;
        }
    }

    class cmd {
        public $id;
        private $order = 0;
        private $eqLogicId;
        private $logicalId;
        private $name;
        private $unit;
        private $isHistorized;
        private $isVisible;
        public $type;
        public $subType;
        public $value;
        public $eventDate;
        private $commandCache = [];

        public function getId() { return $this->id; }
        public function getOrder() { return $this->order; }
        public function setOrder($order) { $this->order = $order; }
        public function setName($name) { $this->name = $name; }
        public function getName() { return $this->name; }
        public function setLogicalId($id) { $this->logicalId = $id; }
        public function getLogicalId() { return $this->logicalId; }
        public function setEqLogic_id($id) { $this->eqLogicId = $id; }
        public function getEqLogic() { return eqLogic::byId($this->eqLogicId); }
        public function setUnite($unit) { $this->unit = $unit; }
        public function getUnite() { return $this->unit; }
        public function setIsHistorized($value) { $this->isHistorized = $value; }
        public function getIsHistorized() { return $this->isHistorized; }
        public function setIsVisible($value) { $this->isVisible = $value; }
        public function getIsVisible() { return $this->isVisible; }
        public function getCache($key) { return $key === 'value' ? $this->value : ($this->commandCache[$key] ?? null); }
        public function setCache($values) { $this->commandCache = $values; $this->value = $values['value']; }
        public function setType($type) { $this->type = $type; }
        public function getType() { return $this->type; }
        public function setSubType($subType) { $this->subType = $subType; }
        public function getSubType() { return $this->subType; }
        public function event($value, $datetime = null) { $this->value = $value; $this->eventDate = $datetime; }
        public function save() {
            $this->preSave();
            $equipment = $this->getEqLogic();
            if ($equipment !== null) {
                $equipment->commands[$this->logicalId] = $this;
            }
        }
        public function remove() {
            history::removes($this->id);
            unset($this->getEqLogic()->commands[$this->logicalId]);
        }
        public function __call($method, $args) {
            if (strpos($method, 'set') !== 0) {
                throw new \LogicException('Méthode Jeedom inattendue : ' . $method);
            }
        }
    }

    class log {
        public static $messages = [];
        public static $onMessage;

        public static function add($plugin, $level, $message) {
            self::$messages[] = [$plugin, $level, $message];
            if (self::$onMessage !== null) {
                (self::$onMessage)($message);
            }
        }
    }
}

namespace Jeedom\Kraken {
    require_once __DIR__ . '/../core/class/kraken.class.php';
    require_once __DIR__ . '/../core/class/krakenCurrencyNames.class.php';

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
        $reply = $GLOBALS['reply'];
        return $reply instanceof \Closure ? $reply($GLOBALS['requestUrl']) : $reply;
    }

    function curl_getinfo($curl, $option) {
        return $GLOBALS['status'];
    }

    function curl_close($curl) {
    }

    function stream_socket_client($address, &$errorCode, &$error, $timeout, $flags, $context = null) {
        expect('tls://ws-auth.kraken.com:443', $address, 'Endpoint du WebSocket privé Kraken');
        $errorCode = 0;
        $error = '';
        return $GLOBALS['mockWebSocketClient'];
    }

    function expect($expected, $actual, $message) {
        if ($expected !== $actual) {
            throw new \LogicException($message . ': ' . var_export($actual, true));
        }
    }

    function readSocketBytes($socket, $length) {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = fread($socket, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                throw new \RuntimeException('Le serveur WebSocket de test a perdu la connexion.');
            }
            $data .= $chunk;
        }
        return $data;
    }

    function readClientFrame($socket) {
        $header = readSocketBytes($socket, 2);
        $first = ord($header[0]);
        $second = ord($header[1]);
        if (($second & 0x80) === 0) {
            throw new \RuntimeException('La trame cliente n’est pas masquée.');
        }
        $length = $second & 0x7f;
        if ($length === 126) {
            $length = unpack('n', readSocketBytes($socket, 2))[1];
        } elseif ($length === 127) {
            $extended = unpack('Nhigh/Nlow', readSocketBytes($socket, 8));
            if ($extended['high'] !== 0) {
                throw new \RuntimeException('La trame cliente de test est trop volumineuse.');
            }
            $length = $extended['low'];
        }
        $mask = readSocketBytes($socket, 4);
        $payload = readSocketBytes($socket, $length);
        $maskStream = substr(str_repeat($mask, (int) ceil($length / 4)), 0, $length);
        return ['opcode' => $first & 0x0f, 'payload' => $payload ^ $maskStream];
    }

    function writeServerFrame($socket, $opcode, $payload) {
        $length = strlen($payload);
        $header = chr(0x80 | $opcode);
        if ($length <= 125) {
            $header .= chr($length);
        } elseif ($length <= 65535) {
            $header .= chr(126) . pack('n', $length);
        } else {
            $header .= chr(127) . pack('NN', 0, $length);
        }
        if (fwrite($socket, $header . $payload) !== strlen($header . $payload)) {
            throw new \RuntimeException('Impossible d’écrire une trame WebSocket de test.');
        }
    }

    function runMockWebSocketServer($socket, bool $duplicateAccept) {
        try {
            stream_set_timeout($socket, 10);
            $request = '';
            while (strpos($request, "\r\n\r\n") === false) {
                $request .= readSocketBytes($socket, 1);
            }
            if (strpos($request, "GET /v2 HTTP/1.1\r\n") !== 0
                || !preg_match('/^Sec-WebSocket-Key: ([^\r\n]+)/mi', $request, $keyMatch)) {
                throw new \RuntimeException('Requête d’ouverture WebSocket incorrecte.');
            }
            $accept = base64_encode(sha1($keyMatch[1] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            $acceptHeader = 'Sec-WebSocket-Accept: ' . $accept . "\r\n";
            $handshake = "HTTP/1.1 101 Switching Protocols\r\n"
                . "Upgrade: websocket\r\nConnection: keep-alive\r\nConnection: Upgrade\r\n"
                . "Set-Cookie: mock-a=1\r\nSet-Cookie: mock-b=2\r\n"
                . $acceptHeader . ($duplicateAccept ? $acceptHeader : '') . "\r\n";
            fwrite($socket, $handshake);

            if ($duplicateAccept) {
                if (fread($socket, 1) !== '' || !feof($socket)) {
                    throw new \LogicException('Aucune souscription ne doit être envoyée après une ouverture ambiguë.');
                }
                fclose($socket);
                exit(0);
            }

            $subscription = readClientFrame($socket);
            if ($subscription['opcode'] !== 1) {
                throw new \RuntimeException('La souscription WebSocket doit être une trame texte.');
            }
            $subscription = json_decode($subscription['payload']);
            if ($subscription->method !== 'subscribe'
                || $subscription->params->channel !== 'balances'
                || $subscription->params->snapshot !== true
                || $subscription->params->token !== 'fake-websocket-token') {
                throw new \RuntimeException('La souscription au canal balances est incorrecte.');
            }
            writeServerFrame($socket, 1, '{"method":"subscribe","result":{"channel":"balances"},"success":true}');
            writeServerFrame($socket, 9, 'probe');
            $pong = readClientFrame($socket);
            if ($pong['opcode'] !== 10 || $pong['payload'] !== 'probe') {
                throw new \RuntimeException('Le client n’a pas répondu au ping WebSocket.');
            }
            writeServerFrame($socket, 1, '{"channel":"balances","type":"snapshot","data":['
                . '{"asset":"DOT","balance":7,"wallets":[{"type":"spot","balance":1},{"type":"earn","balance":6}]},'
                . '{"asset":"ETH","balance":0.875,"wallets":[{"type":"spot","balance":0.25},{"type":"earn","balance":0.625}]},'
                . '{"asset":"SOL","balance":4,"wallets":[{"type":"earn","balance":4}]}]}');
            fclose($socket);
            exit(0);
        } catch (\Throwable $e) {
            fwrite(STDERR, $e->getMessage() . "\n");
            fclose($socket);
            exit(1);
        }
    }

    function withMockWebSocketServer(callable $read, bool $duplicateAccept = false) {
        if (!function_exists('pcntl_fork') || !function_exists('stream_socket_pair')) {
            throw new \RuntimeException('Les tests WebSocket nécessitent pcntl et les sockets Unix.');
        }
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($sockets === false) {
            throw new \RuntimeException('Impossible de créer le socket local du test WebSocket.');
        }
        $serverPid = pcntl_fork();
        if ($serverPid === -1) {
            fclose($sockets[0]);
            fclose($sockets[1]);
            throw new \RuntimeException('Impossible de démarrer le serveur WebSocket de test.');
        }
        if ($serverPid === 0) {
            fclose($sockets[0]);
            runMockWebSocketServer($sockets[1], $duplicateAccept);
        }
        fclose($sockets[1]);
        $GLOBALS['mockWebSocketClient'] = $sockets[0];
        try {
            $result = $read();
        } finally {
            $GLOBALS['mockWebSocketClient'] = null;
            if (is_resource($sockets[0])) {
                fclose($sockets[0]);
            }
            pcntl_waitpid($serverPid, $serverStatus);
        }
        expect(true, pcntl_wifexited($serverStatus) && pcntl_wexitstatus($serverStatus) === 0, 'Échange WebSocket simulé complet');
        return $result;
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

    $GLOBALS['reply'] = '{"error":["EAPI:Rate limit exceeded"]}';
    try {
        Api::getLedgerPage('fake-api-key', base64_encode('fake-secret-for-tests'), '1616492376596', null);
        throw new \LogicException('Une limite d’appels du registre ne doit pas produire de page vide.');
    } catch (\RuntimeException $e) {
        expect(Api::RATE_LIMITED, $e->getCode(), 'La limite Kraken est distinguée pour permettre un recul puis une nouvelle tentative');
    }

    $tradeNonce = '1616492376597';
    $tradeBody = '{"nonce":1616492376597,"type":"all","trades":true,"consolidate_taker":false,"ledgers":true,"limit":100,"with_cursor":true}';
    $GLOBALS['reply'] = '{"error":[],"result":{"trades":{"TRADE1":{"time":"1524820000.0","type":"buy","pair":"XXBTZEUR","vol":"0.5","cost":"50","fee":"0.05","margin":"20","ledgers":["LEDGER1"]}},"cursor":{"next":"next-cursor"}}}';
    [$marginTrades, $tradeCursor] = Api::getMarginTradePage('fake-api-key', base64_encode('fake-secret-for-tests'), $tradeNonce, null);
    expect('next-cursor', $tradeCursor, 'La pagination de TradesHistory transmet son curseur opaque');
    expect('TRADE1', array_key_first($marginTrades), 'Les identifiants de transactions sont préservés pour le rapprochement');
    expect('https://api.kraken.com/0/private/TradesHistory', $GLOBALS['requestUrl'], 'Endpoint privé de l’historique des transactions');
    expect($tradeBody, $GLOBALS['requestOptions'][CURLOPT_POSTFIELDS], 'Nonce numérique et options de TradesHistory');
    $expectedTradeSign = base64_encode(hash_hmac(
        'sha512',
        '/0/private/TradesHistory' . hash('sha256', $tradeNonce . $tradeBody, true),
        'fake-secret-for-tests',
        true
    ));
    expect('API-Sign: ' . $expectedTradeSign, $GLOBALS['requestOptions'][CURLOPT_HTTPHEADER][2],
        'Signature HMAC de TradesHistory calculée sur le corps exact');

    $cursorBody = '{"nonce":1616492376598,"type":"all","trades":true,"consolidate_taker":false,"ledgers":true,"limit":100,"with_cursor":true,"cursor":"next-cursor"}';
    $GLOBALS['reply'] = '{"error":[],"result":{"trades":{}}}';
    Api::getMarginTradePage('fake-api-key', base64_encode('fake-secret-for-tests'), '1616492376598', 'next-cursor');
    expect($cursorBody, $GLOBALS['requestOptions'][CURLOPT_POSTFIELDS], 'Le curseur est encodé comme une chaîne JSON');
    try {
        Api::getMarginTradePage('fake-api-key', base64_encode('fake-secret-for-tests'), 'not-a-nonce', null);
        throw new \LogicException('Un nonce non numérique ne doit pas être utilisé dans un corps JSON signé.');
    } catch (\RuntimeException $e) {
        expect(true, strpos($e->getMessage(), 'Nonce') !== false, 'Le nonce invalide est refusé avant la requête');
    }
    $GLOBALS['reply'] = '{"error":["EGeneral:Permission denied"]}';
    try {
        Api::getMarginTradePage('fake-api-key', base64_encode('fake-secret-for-tests'), '1616492376599', null);
        throw new \LogicException('Une permission TradesHistory manquante doit être signalée.');
    } catch (\RuntimeException $e) {
        expect(true, strpos($e->getMessage(), 'Query closed orders & trades') !== false,
            'La permission supplémentaire est expliquée explicitement');
    }

    $GLOBALS['reply'] = '{"error":[],"result":{"XXBTZEUR":{"base":"XXBT","quote":"ZEUR","altname":"XBTEUR"}}}';
    $tradeAssets = Api::getTradePairAssets();
    expect(['base' => 'XXBT', 'quote' => 'ZEUR'], $tradeAssets['XXBTZEUR'], 'La paire Kraken fournit ses actifs sous-jacents');
    expect($tradeAssets['XXBTZEUR'], $tradeAssets['XBTEUR'], 'Le nom alternatif de la paire est également indexé');
    expect('https://api.kraken.com/0/public/AssetPairs', $GLOBALS['requestUrl'], 'La correspondance des paires est récupérée publiquement');

    $GLOBALS['reply'] = '{"error":[],"result":{"XXBTZEUR":[["10","1",1741005600],["20","1",1741005625],["30","1",1741005640]]}}';
    expect(20.0, Api::getEuroRateAt('XXBTZEUR', 1741005630.0), 'Seul le dernier cours antérieur à la cession est utilisé');
    expect(false, isset($GLOBALS['requestOptions'][CURLOPT_HTTPHEADER]), 'Les cours historiques n’utilisent pas la clé privée');
    $tradeRequest = $GLOBALS['requestUrl'];
    expect(20.0, Api::getEuroRateAt('XXBTZEUR', 1741005630.0), 'Un cours historique déjà consulté est réutilisé');
    expect($tradeRequest, $GLOBALS['requestUrl'], 'Un cours en cache ne déclenche aucun nouvel appel');
    expect(null, Api::getEuroRateAt('XXBTZEUR', 1741005705.0), 'Un cours historique de plus d’une minute est écarté');
    expect(30.0, Api::getEuroRateAt('XXBTZEUR', 1741005705.0, 900), 'La recherche élargie réutilise le dernier cours antérieur sans reprendre le cache fiscal');

    $GLOBALS['status'] = 200;
    $GLOBALS['reply'] = json_encode(['result' => ['data' => ['EOS' => [
        'price' => ['2.298052', '2.20434'],
        'timestamp' => [1546214400000, 1546300800000],
    ]]]], JSON_THROW_ON_ERROR);
    expect(2.298052, Api::getChartEuroRateAt('EOS', 1546297199.0),
        'Le point journalier antérieur à la clôture française est utilisé, pas celui du lendemain UTC');
    expect('https://iapi.kraken.com/api/internal/markets/all/market-charts?timeframe=all&quote_symbol=EUR&symbol=EOS',
        $GLOBALS['requestUrl'], 'Le graphique Kraken est demandé en EUR pour tout l’historique EOS');
    $chartHeaders = $GLOBALS['requestOptions'][CURLOPT_HTTPHEADER];
    expect(true, in_array('Origin: https://www.kraken.com', $chartHeaders, true)
        && in_array('Referer: https://www.kraken.com/', $chartHeaders, true)
        && strpos($chartHeaders[3], 'User-Agent: Mozilla/') === 0,
        'La requête publique au graphique envoie les en-têtes de navigateur nécessaires sans cookie ni clé');
    $chartRequest = $GLOBALS['requestUrl'];
    expect(2.298052, Api::getChartEuroRateAt('EOS', 1546297199.0), 'Les données du graphique sont mises en cache par actif');
    expect($chartRequest, $GLOBALS['requestUrl'], 'Une série déjà mise en cache ne déclenche pas un nouvel appel');
    expect(null, Api::getChartEuroRateAt('EOS', 1546560000.0), 'Un point journalier vieux de plus de 48 heures est refusé');

    $GLOBALS['reply'] = '{"error":[],"result":{"token":"fake-websocket-token","expires":900}}';
    $walletBalances = withMockWebSocketServer(static function () {
        return Api::getWalletBalances('fake-api-key', base64_encode('fake-secret-for-tests'), '1616492376595');
    });
    expect(
        ['DOT' => '7', 'ETH' => '0.875', 'SOL' => '4'],
        $walletBalances,
        'Le solde agrégé de Kraken est utilisé sans additionner Spot et Earn une seconde fois'
    );
    expect('https://api.kraken.com/0/private/GetWebSocketsToken', $GLOBALS['requestUrl'], 'Endpoint privé du jeton WebSocket');
    expect('{"nonce":1616492376595}', $GLOBALS['requestOptions'][CURLOPT_POSTFIELDS], 'Nonce du jeton WebSocket');
    expect(
        'API-Sign: 2/94i7ac6nfbNZKgCpxglX5kal5v8uBsfv2tF5i/oox8iD3uufoIuokCS+lXJdtDymF6P0ox7WDQQStDNSP95g==',
        $GLOBALS['requestOptions'][CURLOPT_HTTPHEADER][2],
        'Signature de référence du jeton WebSocket'
    );

    withMockWebSocketServer(static function () {
        try {
            WebSocketBalances::get('fake-websocket-token');
            throw new \LogicException('Un en-tête Sec-WebSocket-Accept répété doit être refusé.');
        } catch (\RuntimeException $e) {
            expect(true, strpos($e->getMessage(), 'Impossible de vérifier') !== false, 'Ouverture ambiguë signalée');
        }
    }, true);

    expect(
        ['DOT' => '7', 'ETH' => '0.875', 'SOL' => '4'],
        WebSocketBalances::parseSnapshot('{"channel":"balances","type":"snapshot","data":['
            . '{"asset":"DOT","balance":7,"wallets":[{"type":"spot","balance":1},{"type":"earn","balance":6}]},'
            . '{"asset":"ETH","balance":0.875,"wallets":[{"type":"spot","balance":0.25},{"type":"earn","balance":0.625}]},'
            . '{"asset":"SOL","balance":4,"wallets":[{"type":"earn","balance":4}]}]}'),
        'Instantané valide normalisé sans doubler les soldes Earn'
    );
    foreach ([
        '{"channel":"balances","type":"update","data":[]}',
        '{"channel":"balances","type":"snapshot","data":[{"asset":"BTC","balance":"NaN"}]}',
        '{"channel":"balances","type":"snapshot","data":[{"asset":"BTC","balance":1},{"asset":"BTC","balance":2}]}',
    ] as $invalidSnapshot) {
        try {
            WebSocketBalances::parseSnapshot($invalidSnapshot);
            throw new \LogicException('Un instantané incomplet ou ambigu ne doit pas être accepté.');
        } catch (\RuntimeException $e) {
            expect(true, strpos($e->getMessage(), 'invalide') !== false, 'Instantané WebSocket invalide signalé');
        }
    }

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
    $GLOBALS['reply'] = '{"error":["EGeneral:Permission denied"]}';
    try {
        Api::getWalletBalances('fake-api-key', base64_encode('fake-secret-for-tests'), '1616492376596');
        throw new \LogicException('Une permission WebSocket manquante doit être signalée.');
    } catch (\RuntimeException $e) {
        expect(true, strpos($e->getMessage(), 'WebSocket interface - On') !== false, 'Permission WebSocket manquante expliquée');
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
        'BTC/USDT' => ['c' => ['20000', '1']],
        'USDC/BTC' => ['c' => ['0.00004', '1']],
        'SOL/USDT' => ['c' => ['100', '1']],
        'DOT/SOL' => ['c' => ['0.05', '1']],
        'DOT/EUR' => ['c' => ['4', '1']],
        'ETH/USD' => ['c' => ['1600', '1']],
        'EUR/USD' => ['c' => ['1.25', '1']],
        'SOL/EUR' => ['c' => ['100', '1']],
        'USD/JPY' => ['c' => ['150', '1']],
        'ZERO/EUR' => ['c' => ['0', '1']],
    ]]);
    $holdings = ['BTC' => '0.5', 'BTC.F' => '0.125', 'ETH.B' => '0.25', 'USD' => '100', 'BTC2' => '0', 'ZERO' => '3'];
    expect(
        [['BTC' => 15000.0, 'ETH' => 320.0, 'USD' => 80.0], ['ZERO' => true]],
        Market::valueHoldings($holdings, 'EUR'),
        'Paire directe préférée, conversion USD/EUR inversée, Earn regroupé et cours manquant signalé'
    );
    expect(
        [['BTC' => 2437500.0, 'ETH' => 60000.0, 'USD' => 15000.0], ['ZERO' => true]],
        Market::valueHoldings($holdings, 'JPY'),
        'La devise choisie change réellement les valeurs numériques'
    );
    expect('https://api.kraken.com/0/public/Ticker?assetVersion=1', $GLOBALS['requestUrl'], 'Endpoint public de valorisation');
    expect(false, isset($GLOBALS['requestOptions'][CURLOPT_HTTPHEADER]), 'Aucun identifiant envoyé à l’API publique');
    expect([['EUR' => 25.0], []], Market::valueHoldings(['EUR' => '25', 'BTC' => '0'], 'EUR'), 'La devise détenue garde sa valeur nominale');
    expect(
        ['BTC', 'DOT', 'EUR', 'SOL', 'USD', 'USDC', 'USDT'],
        Market::quoteCurrencies(['BTC.F' => '0.5', 'SOL' => '0', 'EUR' => '100']),
        'Les unités proposées incluent les actifs détenus et leurs paires directes, sans distinction fiat ou crypto'
    );
    expect(['BTC', 'SOL', 'USDT'], Market::quoteCurrencies(['USDT' => '1']), 'Les propositions dépendent du portefeuille source');
    expect(
        [['BTC' => 10000.0, 'USDT' => 10.0, 'DOT' => 5.0], []],
        Market::valueHoldings(['BTC' => '0.5', 'USDT' => '10', 'DOT' => '1'], 'USDT'),
        'La conversion de DOT passe par SOL, un intermédiaire découvert dans les paires Kraken'
    );
    expect(
        [['ETH' => 1280.0, 'DOT' => 8.0, 'SOL' => 100.0], ['DOT99' => true, 'DOT28' => true, 'ETH2' => true, 'SOL03' => true]],
        Market::valueHoldings(['eth2.S' => '1', 'DOT' => '1', 'DOT28.s' => '1', 'SOL03.S' => '1',
            'DOT99.S' => '1', 'DOT28' => '1', 'ETH2' => '1', 'SOL03' => '1'], 'EUR'),
        'Les alias de staking connus sont valorisés sans déduire le sous-jacent des autres symboles numériques'
    );

    $equipment = new class extends \kraken {
        public $id = 1;
        public $enabled = false;
        public $canRead = true;
        public $config = [];
        public $display = [];
        public $status = [];
        public $refreshCount = 0;
        public $widgetRefreshCount = 0;
        public $failure = null;
        public $commands = [];

        public function getId() { return $this->id; }
        public function getIsEnable() { return $this->enabled; }
        public function hasRight($right) { return $this->canRead; }
        public function getConfiguration($key) { return $this->config[$key] ?? ''; }
        public function setConfiguration($key, $value) { $this->config[$key] = $value; }
        public function getDisplay($key) { return $this->display[$key] ?? ''; }
        public function getStatus($key) { return $this->status[$key] ?? ''; }
        public function setStatus($key, $value) { $this->status[$key] = $value; }
        public function getHumanName() { return 'Kraken Test'; }
        public function getCmd($type = null, $id = null, $visible = null) {
            if ($id !== null) {
                return $this->commands[$id] ?? null;
            }
            return array_filter($this->commands, static function ($cmd) use ($type, $visible) {
                return ($type === null || $cmd->type === $type) && (!$visible || $cmd->getIsVisible());
            });
        }

        public function checkAndUpdateCmd($cmd, $value) {
            $changed = $cmd->value !== $value;
            $this->commands[$cmd->getLogicalId()] = $cmd;
            $cmd->event($value);
            return $changed;
        }

        public function refreshWidget() { $this->widgetRefreshCount++; }

        public function refresh(): void {
            $this->refreshCount++;
            if ($this->failure !== null) {
                throw $this->failure;
            }
        }
    };

    $taxEquipment = clone $equipment;
    $taxEquipment->id = 21;
    $taxEquipment->config = ['equipmentType' => 'taxReport', 'taxWalletId' => '22'];
    $taxEquipment->commands = [];
    \eqLogic::$equipments[21] = $taxEquipment;
    $taxEquipment->postSave();
    expect([
        ['action', 'recalculate_tax_report'],
        ['info', 'numeric', 1],
    ], [
        [$taxEquipment->getCmd('action', 'recalculate_tax_report')->type, $taxEquipment->getCmd('action', 'recalculate_tax_report')->getLogicalId()],
        [$taxEquipment->getCmd('info', 'tax_history:portfolio_value')->type,
            $taxEquipment->getCmd('info', 'tax_history:portfolio_value')->getSubType(),
            $taxEquipment->getCmd('info', 'tax_history:portfolio_value')->getIsHistorized()],
    ], 'Un équipement fiscal crée une commande de recalcul explicite et des commandes numériques historisées');
    $valueCmd = $taxEquipment->getCmd('info', 'tax_history:portfolio_value');
    $valueCmd->id = 801;
    $legacy = new \krakenCmd();
    $legacy->id = 802;
    $legacy->setEqLogic_id(21);
    $legacy->setLogicalId('tax_history:sale_gain');
    $legacy->setType('info');
    $legacy->save();
    $quantity = new \krakenCmd();
    $quantity->id = 803;
    $quantity->setEqLogic_id(21);
    $quantity->setLogicalId('tax_history:quantity:BTC');
    $quantity->setType('info');
    $quantity->setIsHistorized(1);
    $quantity->save();
    $storeTaxReport = new \ReflectionMethod(\kraken::class, 'storeTaxReport');
    if (PHP_VERSION_ID < 80100) {
        $storeTaxReport->setAccessible(true);
    }
    $savedFiscalReport = [
        'asOf' => '01/03/2026 12:00:00',
        'years' => [[
            'year' => 2026, 'provisional' => true, 'value' => null, 'composition' => [], 'sales' => [],
        ], [
            'year' => 2025, 'provisional' => false, 'value' => 1200.0, 'composition' => ['BTC' => 1.0],
            'sales' => [[
                'date' => '02/06/2025 14:30:00', 'walletValue' => 1100.0, 'composition' => ['BTC' => 3.0], 'gain' => 30.0,
            ], [
                'date' => '02/06/2025 14:30:00', 'walletValue' => 1000.123456789, 'composition' => ['BTC' => 2.0], 'gain' => 35.0,
            ], [
                'date' => '03/06/2025 14:30:00', 'walletValue' => null, 'composition' => null,
            ]],
        ]],
    ];
    \DB::$archive[801] = ['2025-01-01 12:00:00' => '987'];
    \DB::$archive[802] = ['2025-06-02 14:30:00' => '35'];
    $storeTaxReport->invoke($taxEquipment, $savedFiscalReport);
    expect([
        801 => ['2025-06-02 14:30:00' => '1000.123456789', '2025-12-31 23:59:59' => '1200'],
        803 => ['2025-06-02 14:30:00' => '2', '2025-12-31 23:59:59' => '1', '2026-03-01 12:00:00' => '0'],
    ], \DB::$archive, 'Les valeurs et quantités exactes remplacent directement les archives, le dernier point gagne à date égale');
    expect(null, $valueCmd->eventDate, 'Un recalcul ne génère pas d’événement de commande rétroactif');
    expect(null, $taxEquipment->getCmd('info', 'tax_history:sale_gain'), 'Les commandes fiscales obsolètes sont retirées');
    expect([30, 35], array_column(json_decode($taxEquipment->config['taxReportSnapshot'], true)['years'][1]['sales'], 'gain'),
        'Les cessions simultanées et leurs gains restent distincts dans le rapport');
    $taxWalletForRead = clone $equipment;
    $taxWalletForRead->id = 22;
    $taxWalletForRead->enabled = true;
    $taxWalletForRead->config = ['walletCredentials' => 'crypt:readable-wallet'];
    \eqLogic::$equipments = [21 => $taxEquipment, 22 => $taxWalletForRead];
    expect('01/03/2026 12:00:00', \kraken::getSavedTaxReport(21)['asOf'],
        'Le panneau peut lire le rapport stocké sans relancer le calcul lorsque les équipements sont accessibles');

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
    $refreshValuation->invoke($equipment, [
        'BTC' => '0.625',
        'DOT' => '7',
        'ETH' => '0.875',
        'SOL' => '4',
        'EUR' => '25',
    ]);
    expect(
        [28.0, 1120.0, 400.0],
        [
            $equipment->getCmd('info', 'valuation:DOT')->value ?? null,
            $equipment->getCmd('info', 'valuation:ETH')->value ?? null,
            $equipment->getCmd('info', 'valuation:SOL')->value ?? null,
        ],
        'Les soldes Kraken normalisés de Spot et Earn sont valorisés par actif'
    );
    expect('Aucun', $equipment->getCmd('info', 'unpriced_assets')->value, 'Les trois positions de staking ont un cours');
    $total = $equipment->getCmd('info', 'valuation_total');
    expect(
        ['info', 'numeric', 'EUR', 16573.0],
        [$total->type, $total->subType, $total->getUnite(), $total->value],
        'Le total inclut les cryptos stakées et les soldes en devises'
    );
    expect([1, 1, 0, 0], [
        $equipment->getCmd('info', 'valuation:BTC')->getIsHistorized(),
        $total->getIsHistorized(),
        $equipment->getCmd('info', 'unpriced_assets')->getIsHistorized(),
        $equipment->getCmd('info', 'last_refresh')->getIsHistorized(),
    ], 'Les valeurs et le total sont historisés à la création, pas les états textuels');

    $total->setIsHistorized(0);
    $equipment->config['quoteCurrency'] = 'JPY';
    $refreshValuation->invoke($equipment, ['BTC' => '1', 'ZERO' => '3']);
    expect(['EUR', 16573.0], [$total->getUnite(), $total->value], 'Un relevé incomplet n’écrase pas le dernier total ni son unité');
    $refreshValuation->invoke($equipment, []);
    expect(['JPY', 0], [$total->getUnite(), $total->value], 'Un portefeuille vide remet le total à zéro dans la devise choisie');
    expect(0, $equipment->getCmd('info', 'valuation_total')->getIsHistorized(), 'Une actualisation avec changement de devise ne réactive pas l’historisation');
    $equipment->config['quoteCurrency'] = 'USDT';
    $equipment->config['sortAssetCommandsAtSave'] = '1';
    $refreshValuation->invoke($equipment, ['BTC' => '0.5', 'USDT' => '10']);
    $equipment->getCmd('info', 'valuation:BTC')->setOrder(1);
    $equipment->getCmd('info', 'valuation:USDT')->setOrder(0);
    $refreshValuation->invoke($equipment, ['BTC' => '0.5', 'USDT' => '10']);
    expect(['USDT', 10010.0], [$total->getUnite(), $total->value], 'Le total Jeedom utilise la crypto de valorisation');
    expect(true, $equipment->getCmd('info', 'valuation:BTC')->getOrder() < $equipment->getCmd('info', 'valuation:USDT')->getOrder(),
        'Chaque actualisation retrie les valeurs par ordre décroissant');
    expect(count($equipment->commands) - 1, $equipment->getCmd('info', 'last_refresh')->getOrder(),
        'Chaque actualisation laisse la date de mise à jour en dernier');

    $equipment->config = [];
    try {
        $equipment->preSave();
        throw new \LogicException('Un type doit être choisi avant de sauvegarder.');
    } catch (\RuntimeException $e) {
        expect(true, strpos($e->getMessage(), 'type') !== false, 'Le type vide est refusé');
    }
    $equipment->config = ['walletCredentials' => 'crypt:existing', 'newApiKey' => '', 'newApiSecret' => ''];
    $equipment->preSave();
    expect('wallet', $equipment->config['equipmentType'], 'Un portefeuille historique est conservé');

    $valuationSource = clone $equipment;
    $valuationSource->id = 20;
    $valuationSource->config = ['equipmentType' => 'valuation', 'quoteCurrency' => 'EUR'];
    \eqLogic::$equipments[20] = $valuationSource;
    $equipment->config = ['equipmentType' => 'allocation', 'valuationId' => '20'];
    $equipment->commands = [];
    $equipment->preSave();
    $refreshAllocation = new \ReflectionMethod(\kraken::class, 'refreshAllocation');
    if (PHP_VERSION_ID < 80100) {
        $refreshAllocation->setAccessible(true);
    }
    $equipment->config['sortAssetCommandsAtSave'] = '1';
    $refreshAllocation->invoke($equipment, ['BTC' => '0.5', 'EUR' => '4000']);
    expect([75.0, 25.0, '%'], [
        $equipment->getCmd('info', 'allocation:BTC')->value,
        $equipment->getCmd('info', 'allocation:EUR')->value,
        $equipment->getCmd('info', 'allocation:EUR')->getUnite(),
    ], 'Les parts incluent les devises et totalisent 100 %');
    expect(true, $equipment->getCmd('info', 'allocation:BTC')->getOrder() < $equipment->getCmd('info', 'allocation:EUR')->getOrder(),
        'Chaque actualisation retrie les parts par ordre décroissant');
    expect(count($equipment->commands) - 1, $equipment->getCmd('info', 'last_refresh')->getOrder(),
        'La date de dernière actualisation reste en dernier après le tri des parts');
    expect(1, $equipment->getCmd('info', 'allocation:BTC')->getIsHistorized(), 'Une nouvelle part est historisée par défaut');
    $standardWidget = $equipment->toHtml();
    expect(true, strpos($standardWidget, 'Commandes standard') !== false, 'Le camembert est désactivé par défaut');

    $btcPart = $equipment->getCmd('info', 'allocation:BTC');
    $btcPart->id = 31;
    $eurPart = $equipment->getCmd('info', 'allocation:EUR');
    $eurPart->id = 32;
    $equipment->display['allocationPie'] = '1';
    $pie = $equipment->toHtml();
    expect(false, strpos($pie, 'Commandes standard') !== false, 'Le camembert remplace les commandes standard');
    expect(1, preg_match('/^\s*<div class="eqLogic eqLogic-widget[^"]*"[^>]*>\s*<div class="widget-name".*?<\/div>\s*<div class="cmds">\s*<style>/s', $pie),
        'Le template Jeedom conserve le bandeau standard et remplace uniquement le contenu des commandes');
    preg_match('/data-eqLogic_uid="([^"]+)"/', $pie, $tile);
    $chartConfigPattern = '/^\s*const config = (.+)$/m';
    preg_match($chartConfigPattern, $pie, $config);
    $chart = json_decode($config[1] ?? '', true, 512, JSON_THROW_ON_ERROR);
    expect('.eqLogic[data-eqLogic_uid="' . $tile[1] . '"] .kraken-allocation-chart',
        $chart['selector'], 'Le template du graphique cible la tuile rendue, sans marqueur résiduel');
    expect([
        ['name' => 'BTC', 'y' => 75, 'showInLegend' => true, 'historyCmdId' => 31],
        ['name' => 'EUR', 'y' => 25, 'showInLegend' => true, 'historyCmdId' => 32],
    ], $chart['points'], 'Chaque part historisée cible sa propre commande');
    expect(false, $chart['mobile'], 'Sur ordinateur, le clic est transmis au gestionnaire natif');
    expect(true, strpos($pie, 'Highcharts.chart(host') !== false, 'Le camembert utilise Highcharts');
    expect(true, strpos($pie, 'Kraken Test') !== false, 'Le widget conserve son titre');
    expect(true, strpos($pie, 'data-cmd_id="12"') !== false, 'Le widget conserve le bouton actualiser');
    $eurPart->setIsHistorized(0);
    $mobilePie = $equipment->toHtml('mobile');
    expect(1, preg_match('/<center>\s*<span class="widget-name">.*?<\/span>\s*<div style="padding: 5px;">\s*<style>/s', $mobilePie),
        'Le rendu mobile conserve le bandeau standard et remplace uniquement son contenu');
    preg_match($chartConfigPattern, $mobilePie, $config);
    $chart = json_decode($config[1] ?? '', true, 512, JSON_THROW_ON_ERROR);
    expect(true, $chart['mobile'], 'Sur mobile, un clic ouvre directement la page d’historique');
    expect(['name' => 'EUR', 'y' => 25, 'showInLegend' => true], $chart['points'][1],
        'Une commande non historisée reste visible, sans lien vers son historique');

    $eurPart->setIsHistorized(1);
    $eurPart->setIsVisible(0);
    preg_match($chartConfigPattern, $equipment->toHtml(), $config);
    $chart = json_decode($config[1] ?? '', true, 512, JSON_THROW_ON_ERROR);
    expect(['name' => 'EUR', 'y' => 25, 'showInLegend' => false, 'color' => 'rgba(127,127,127,0.35)'],
        $chart['points'][1], 'Une part masquée reste grisée, sans lien vers son historique');
    $eurPart->setIsVisible(1);
    $refreshAllocation->invoke($equipment, ['BTC' => '0.5', 'EUR' => '4000']);
    expect(0, $equipment->widgetRefreshCount, 'À parts inchangées, la tuile n’est pas rechargée');

    try {
        $refreshAllocation->invoke($equipment, ['BTC' => '0.5', 'ZERO' => '1']);
        throw new \LogicException('Une répartition incomplète doit être refusée.');
    } catch (\RuntimeException $e) {
        expect(75.0, $equipment->getCmd('info', 'allocation:BTC')->value, 'Une erreur conserve les dernières parts');
    }
    $refreshAllocation->invoke($equipment, []);
    expect('0', $equipment->getCmd('info', 'allocation:BTC')->value, 'Un portefeuille vide remet les parts à zéro');
    expect(1, $equipment->widgetRefreshCount, 'Une variation des parts rafraîchit le camembert');
    expect(true, strpos($equipment->toHtml(), 'Aucune part positive à afficher.') !== false, 'Le camembert affiche un état vide sans part positive');
    $equipment->display['allocationPie'] = '0';
    expect($standardWidget, $equipment->toHtml(), 'Désactiver le camembert rétablit le widget standard');
    $equipment->config['valuationId'] = '999';
    try {
        $equipment->preSave();
        throw new \LogicException('Une répartition sans valorisation valide doit être refusée.');
    } catch (\RuntimeException $e) {
        expect(true, strpos($e->getMessage(), 'valorisation source') !== false, 'La source de répartition est validée');
    }

    if (!class_exists(\Cron\CronExpression::class)) {
        throw new \RuntimeException('Chargez la bibliothèque cron de Jeedom avec -d auto_prepend_file=/chemin/vers/jeedom/vendor/autoload.php.');
    }
    $isRefreshDue = new \ReflectionMethod(\kraken::class, 'isRefreshDue');
    if (PHP_VERSION_ID < 80100) {
        $isRefreshDue->setAccessible(true);
    }
    $firstMinute = new \DateTimeImmutable('2026-07-14 12:05:00');
    $nextMinute = $firstMinute->modify('+1 minute');
    $equipment->config = [];
    expect([true, true], [
        $isRefreshDue->invoke($equipment, $firstMinute),
        $isRefreshDue->invoke($equipment, $nextMinute),
    ], 'Un équipement existant sans horaire est dû chaque minute');
    $equipment->config['autorefresh'] = '*/5 * * * *';
    expect([true, false], [
        $isRefreshDue->invoke($equipment, $firstMinute),
        $isRefreshDue->invoke($equipment, $nextMinute),
    ], 'Un horaire personnalisé est respecté');
    $equipment->config['autorefresh'] = '5 12 14 7 * 2026';
    expect([true, false], [
        $isRefreshDue->invoke($equipment, $firstMinute),
        $isRefreshDue->invoke($equipment, $firstMinute->modify('+1 year')),
    ], 'L’année de l’assistant cron est respectée');
    $equipment->config['autorefresh'] = '*/0 * * * *';
    try {
        $equipment->preSave();
        throw new \LogicException('Un horaire invalide ne doit pas être enregistré.');
    } catch (\RuntimeException $e) {
        expect(true, strpos($e->getMessage(), 'cron') !== false, 'L’horaire invalide est signalé à la sauvegarde');
    }

    $makeEquipment = static function (int $id, array $configuration) use ($equipment) {
        $fixture = clone $equipment;
        $fixture->id = $id;
        $fixture->config = $configuration;
        $fixture->commands = [];
        return $fixture;
    };

    expect(['BTC', 'DOT', 'ETH', 'EUR', 'JPY', 'SOL', 'USD', 'USDC', 'USDT'],
        \kraken::getMarketCurrencies(''), 'Les devises de référence proviennent des paires publiques');
    expect(['BTC', 'DOT', 'ETH', 'JPY', 'SOL', 'USD', 'USDC', 'USDT'],
        \kraken::getMarketCurrencies('EUR'), 'La devise cible est exclue des actifs proposés, y compris avec des conversions intermédiaires');
    $tracker = $makeEquipment(8, ['equipmentType' => 'prices', 'priceCurrency' => 'EUR']);
    $tracker->enabled = true;
    \eqLogic::$equipments = [8 => $tracker];
    $tracker->preSave();
    $tracker->postSave();
    \kraken::cron();
    expect(['refresh', 'last_refresh'], array_keys($tracker->commands), 'Aucun cours ajouté automatiquement');
    expect(null, $tracker->getCmd('info', 'last_refresh')->value, 'Aucun relevé daté sans commande de cours');

    $newPrice = static function (string $asset) use ($tracker): \krakenCmd {
        $command = new \krakenCmd();
        $command->setEqLogic_id($tracker->getId());
        $command->setLogicalId('price:' . $asset);
        $command->setName('Cours ' . $asset);
        $command->setType('info');
        $command->setSubType('numeric');
        return $command;
    };
    $btcPrice = $newPrice('BTC');
    $btcPrice->save();
    $ethPrice = $newPrice('ETH');
    $ethPrice->save();
    \kraken::cron();
    expect([24000.0, 1280.0], [$btcPrice->value, $ethPrice->value], 'Le cron actualise chaque cours sélectionné sans portefeuille');
    expect('EUR', $btcPrice->getUnite(), 'La commande est exprimée dans la devise de référence');
    expect(['refresh', 'last_refresh', 'price:BTC', 'price:ETH'], array_keys($tracker->commands), 'Seuls les cours sélectionnés existent');
    expect(false, $btcPrice->dontRemoveCmd(), 'Une commande de cours peut être retirée');
    expect(true, $tracker->getCmd('action', 'refresh')->dontRemoveCmd(), 'La commande système reste protégée');
    $btcPrice->event(20000.0);
    $manualRefresh = new \ReflectionMethod(\kraken::class, 'refresh');
    $manualRefresh->invoke($tracker);
    expect(24000.0, $btcPrice->value, 'La commande Actualiser utilise aussi le cours public');

    $missingPrice = $newPrice('UNKNOWN');
    try {
        $missingPrice->save();
        throw new \LogicException('Un cours inconnu ne doit pas être ajouté.');
    } catch (\RuntimeException $e) {
        expect(true, strpos($e->getMessage(), 'UNKNOWN') !== false, 'Un cours inconnu est signalé');
    }
    $missingPrice->id = 42;
    $missingPrice->event(3.5);
    $missingPrice->save();
    $tracker->getCmd('info', 'last_refresh')->event('2026-07-14 12:05:00');
    $btcPrice->event(20000.0);
    \log::$messages = [];
    \kraken::cron();
    expect([24000.0, 3.5, '2026-07-14 12:05:00'], [
        $btcPrice->value, $missingPrice->value, $tracker->getCmd('info', 'last_refresh')->value,
    ], 'Un cours absent conserve sa valeur pendant que les autres cours sont actualisés');
    expect(true, strpos(\log::$messages[0][2] ?? '', 'UNKNOWN') !== false, 'Le cron signale le cours absent');

    foreach (['valuation', 'allocation'] as $type) {
        $sortable = $makeEquipment(7, ['equipmentType' => $type]);
        $sortable->enabled = false;
        $sortable->failure = null;
        $ids = ['refresh', 'last_refresh', $type . ':DOT', 'total_or_status', $type . ':SOL', $type . ':BTC'];
        $values = [null, '2026-07-14 12:05:00', '2', '9999', null, '10'];
        foreach ($ids as $position => $id) {
            $cmd = new \krakenCmd();
            $cmd->setLogicalId($id);
            $cmd->setType($id === 'refresh' ? 'action' : 'info');
            $cmd->setSubType($id === 'last_refresh' ? 'string' : 'numeric');
            $cmd->setOrder($position);
            $cmd->event($values[$position]);
            $sortable->commands[$id] = $cmd;
        }
        $order = static function () use ($sortable): array {
            return array_values(array_map(static function (\cmd $cmd): int {
                return $cmd->getOrder();
            }, $sortable->commands));
        };
        $sortable->postAjax();
        expect([0, 1, 2, 3, 4, 5], $order(), 'Sans option, l’ordre manuel reste inchangé');
        $sortable->config['sortAssetCommandsAtSave'] = '1';
        $sortable->postAjax();
        expect([0, 5, 3, 2, 4, 1], $order(), 'Tri décroissant des actifs, sans valeur en bas et date en dernier : ' . $type);
    }

    $credentials = ['walletCredentials' => 'crypt:' . json_encode(['fake-api-key', base64_encode('fake-secret-for-tests')])];
    $valuationConfig = ['equipmentType' => 'valuation', 'walletId' => '2', 'quoteCurrency' => 'EUR'];
    $source = $makeEquipment(2, $credentials + ['autorefresh' => '* * * * * 2000']);
    $valuationA = $makeEquipment(3, $valuationConfig);
    $valuationB = $makeEquipment(4, $valuationConfig);
    $wallet = $makeEquipment(5, $credentials);
    $allocation = $makeEquipment(6, ['equipmentType' => 'allocation', 'valuationId' => '3']);
    \eqLogic::$equipments = [2 => $source, 3 => $valuationA, 4 => $valuationB, 5 => $wallet, 6 => $allocation];
    $requests = [];
    $GLOBALS['reply'] = static function ($url) use (&$requests) {
        $requests[] = $url;
        if ($url === 'https://api.kraken.com/0/private/Balance') {
            return '{"error":[],"result":{"BTC":"0.5"}}';
        }
        if ($url === 'https://api.kraken.com/0/private/GetWebSocketsToken') {
            return '{"error":[],"result":{"token":"fake-websocket-token","expires":900}}';
        }
        throw new \LogicException('Requête inattendue : ' . $url);
    };
    \jeedom::$tmpFolder = sys_get_temp_dir() . '/kraken-cron-test-' . bin2hex(random_bytes(8));
    if (!mkdir(\jeedom::$tmpFolder, 0700)) {
        throw new \RuntimeException('Impossible de créer le dossier de nonce pour les tests cron.');
    }
    $nonceFile = \jeedom::$tmpFolder . '/nonce';
    try {
        \log::$messages = [];
        $lock = fopen($nonceFile, 'c+');
        if ($lock === false) {
            throw new \RuntimeException('Impossible d’ouvrir le verrou de test.');
        }
        try {
            expect(true, flock($lock, LOCK_EX | LOCK_NB), 'Verrou détenu par une autre actualisation');
            \kraken::cron();
            expect([], $requests, 'Un verrou occupé reporte les actualisations sans appel Kraken');
            expect([], \log::$messages, 'Un verrou occupé ne pollue pas le journal du cron');

            try {
                \kraken::getQuoteCurrencies('2');
                throw new \LogicException('Un verrou occupé doit être signalé à la demande de devises.');
            } catch (\RuntimeException $e) {
                expect(true, strpos($e->getMessage(), 'déjà en cours') !== false, 'Le sélecteur conserve son message de reprise');
                $wallet->failure = $e;
            }
            try {
                $wallet->postAjax();
                throw new \LogicException('Le report doit être signalé à la sauvegarde.');
            } catch (\RuntimeException $e) {
                expect(true, strpos($e->getMessage(), 'Équipement sauvegardé') === 0, 'La sauvegarde signale le report à l’écran');
                expect([], \log::$messages, 'Le report à la sauvegarde n’est pas journalisé');
            } finally {
                $wallet->failure = null;
            }
        } finally {
            fclose($lock);
        }

        withMockWebSocketServer([\kraken::class, 'cron']);

        $valuationA->enabled = false;
        $valuationB->config['autorefresh'] = '* * * * * 2000';
        $wallet->enabled = false;
        \kraken::cron();
        $allocation->config['valuationId'] = '999';
        \kraken::cron();
        expect(2, count($requests), 'Le cron ne tente pas de relire une valorisation source désactivée ou absente');
        expect([], \log::$messages, 'Le cron ne journalise pas les répartitions en attente de leur source');
        $allocation->config['valuationId'] = '3';
        $valuationA->enabled = true;
        unset($valuationB->config['autorefresh']);
        $wallet->enabled = true;

        expect(7, file_put_contents($nonceFile, 'invalid'), 'Préparation d’un nonce corrompu');
        \eqLogic::$equipments = [5 => $wallet];
        \kraken::cron();
        expect([['kraken', 'error', 'Kraken Test : Impossible de lire le dernier nonce Kraken.']],
            \log::$messages, 'Un vrai problème de nonce reste journalisé');
        \eqLogic::$equipments = [2 => $source, 3 => $valuationA, 4 => $valuationB, 5 => $wallet, 6 => $allocation];

        expect(1, file_put_contents($nonceFile, '0'), 'Réinitialisation du nonce de test');
        \log::$messages = [];
        $pageRequests = [];
        $GLOBALS['reply'] = static function ($url) use (&$pageRequests): string {
            expect('https://api.kraken.com/0/private/Ledgers', $url, 'Bilan lu dans le registre privé');
            $body = json_decode($GLOBALS['requestOptions'][CURLOPT_POSTFIELDS], true, 512, JSON_THROW_ON_ERROR);
            expect(true, $body['with_cursor'], 'Pagination au curseur demandée');
            $pageRequests[] = $body;
            $second = isset($body['cursor']);
            $ledger = [$second ? 'first' : 'last' => [
                'refid' => $second ? 'A' : 'B', 'time' => time() - ($second ? 3600 : 1800),
                'type' => 'deposit', 'subtype' => '', 'aclass' => 'currency', 'asset' => 'ZEUR',
                'amount' => $second ? '40' : '60', 'fee' => '0', 'balance' => $second ? '40' : '100',
            ]];
            return json_encode(['error' => [], 'result' => [
                'ledger' => $ledger, 'count' => null, 'cursor' => $second ? new \stdClass() : ['next' => 'next+page='],
            ]], JSON_THROW_ON_ERROR);
        };
        $taxLockFile = \jeedom::$tmpFolder . '/tax-report-5.lock';
        $taxLock = fopen($taxLockFile, 'c');
        if ($taxLock === false) {
            throw new \RuntimeException('Impossible d’ouvrir le verrou de concurrence du bilan.');
        }
        try {
            expect(true, flock($taxLock, LOCK_EX | LOCK_NB), 'Un bilan concurrent détient son propre verrou');
            try {
                \kraken::getAnnualTaxReport('5', true);
                throw new \LogicException('Un second bilan du même portefeuille doit être refusé.');
            } catch (\RuntimeException $e) {
                expect(true, strpos($e->getMessage(), 'Un bilan fiscal est déjà en cours') === 0,
                    'La nouvelle demande ne redémarre pas le calcul');
            }
            expect([], $pageRequests, 'Aucun appel Kraken pour la demande concurrente');
        } finally {
            fclose($taxLock);
        }
        \log::$messages = [];
        $lock = fopen($nonceFile, 'c+');
        if ($lock === false) {
            throw new \RuntimeException('Impossible d’ouvrir le verrou de test du bilan fiscal.');
        }
        try {
            expect(true, flock($lock, LOCK_EX | LOCK_NB), 'Une autre actualisation détient le verrou au démarrage du bilan');
            \log::$onMessage = static function (string $message) use ($lock): void {
                if (strpos($message, 'Bilan fiscal : actualisation Kraken en cours') === 0) {
                    flock($lock, LOCK_UN);
                }
            };
            $report = \kraken::getAnnualTaxReport('5', true);
        } finally {
            \log::$onMessage = null;
            fclose($lock);
        }
        expect(100.0, array_sum(array_column($report['years'], 'deposits')), 'Les deux pages du registre alimentent le bilan');
        expect('next+page=', $pageRequests[1]['cursor'], 'Le curseur Kraken est transmis intact');
        expect(true, $pageRequests[1]['nonce'] > $pageRequests[0]['nonce'], 'Un nouveau nonce est signé à chaque page');
        $debugMessages = array_column(\log::$messages, 2);
        expect(['debug'], array_values(array_unique(array_column(\log::$messages, 1))), 'Le suivi du bilan reste au niveau Debug');
        expect([
            'Bilan fiscal : actualisation Kraken en cours, nouvelle tentative de la page 1 dans 1 s.',
            'Bilan fiscal : page 1 lue, écritures cumulées : 1.',
            'Bilan fiscal : page 2 lue, écritures cumulées : 2.',
            'Bilan fiscal : registre complet (pages lues : 2, écritures : 2). Début du calcul annuel et des valorisations.',
        ], array_slice($debugMessages, 1, 4), 'Le bilan signale l’attente, reprend et journalise les pages puis le total du registre complet');
        expect(true, strpos($debugMessages[count($debugMessages) - 1], 'Bilan fiscal : calcul terminé') === 0,
            'La fin du bilan est signalée après le calcul');

        \log::$messages = [];
        $marginRequests = [];
        $marginNow = time();
        $GLOBALS['reply'] = static function (string $url) use (&$marginRequests, $marginNow): string {
            $marginRequests[] = $url;
            if ($url === 'https://api.kraken.com/0/private/Ledgers') {
                return json_encode(['error' => [], 'result' => ['ledger' => [
                    'deposit-entry' => ['refid' => 'D', 'time' => $marginNow - 3600,
                        'type' => 'deposit', 'subtype' => '', 'aclass' => 'currency', 'asset' => 'ZEUR',
                        'amount' => '100', 'fee' => '0', 'balance' => '100'],
                    'margin-open-entry' => ['refid' => 'M-OPEN', 'time' => $marginNow - 1800,
                        'type' => 'margin', 'subtype' => '', 'aclass' => 'currency', 'asset' => 'ZEUR',
                        'amount' => '0', 'fee' => '0', 'balance' => '100'],
                    'margin-close-entry' => ['refid' => 'M-CLOSE', 'time' => $marginNow - 900,
                        'type' => 'margin', 'subtype' => '', 'aclass' => 'currency', 'asset' => 'ZEUR',
                        'amount' => '10', 'fee' => '0.01', 'balance' => '109.99'],
                ]]], JSON_THROW_ON_ERROR);
            }
            if ($url === 'https://api.kraken.com/0/private/TradesHistory') {
                $body = json_decode($GLOBALS['requestOptions'][CURLOPT_POSTFIELDS], true, 512, JSON_THROW_ON_ERROR);
                expect(true, $body['trades'] && $body['ledgers'] && $body['with_cursor'],
                    'TradesHistory demande les exécutions, leurs écritures liées et le curseur');
                return json_encode(['error' => [], 'result' => ['trades' => [
                    'OPEN' => ['time' => (string) ($marginNow - 1800), 'type' => 'buy', 'pair' => 'XXBTZEUR',
                        'vol' => '0.5', 'cost' => '50', 'fee' => '0.05', 'margin' => '20',
                        'ledgers' => ['margin-open-entry']],
                    'CLOSE' => ['time' => (string) ($marginNow - 900), 'type' => 'sell', 'pair' => 'XXBTZEUR',
                        'vol' => '0.5', 'cost' => '90', 'fee' => '0.09', 'margin' => '20', 'postxid' => 'OPEN',
                        'ledgers' => ['margin-close-entry']],
                ]]], JSON_THROW_ON_ERROR);
            }
            if ($url === 'https://api.kraken.com/0/public/AssetPairs') {
                return '{"error":[],"result":{"XXBTZEUR":{"aclass_base":"currency","base":"XXBT","quote":"ZEUR","altname":"XBTEUR","wsname":"XBT/EUR"}}}';
            }
            throw new \LogicException('URL inattendue pendant le rapprochement de marge : ' . $url);
        };
        $report = \kraken::getAnnualTaxReport('5', true);
        expect([true, 'exempt', 89.91, 90.0, 0.09, 50.05, 39.86], [
            $report['marginReconciled'], $report['years'][0]['status'], $report['years'][0]['proceeds'],
            $report['years'][0]['sales'][0]['gross'], $report['years'][0]['sales'][0]['fee'],
            $report['years'][0]['sales'][0]['basis'], $report['years'][0]['sales'][0]['gain'],
        ], 'Le bilan utilise les exécutions liées et non le P/L net du registre');
        expect([
            'https://api.kraken.com/0/private/Ledgers',
            'https://api.kraken.com/0/private/TradesHistory',
            'https://api.kraken.com/0/public/AssetPairs',
        ], $marginRequests, 'TradesHistory et les paires ne sont lus que pour les opérations sur marge');
        expect(true, strpos($report['years'][0]['reason'] ?? '', 'non prise en charge') === false,
            'Une position longue complètement rapprochée ne reste pas bloquée par le registre marge');

        $taxLock = fopen($taxLockFile, 'c');
        if ($taxLock === false) {
            throw new \RuntimeException('Impossible de relire le verrou de concurrence du bilan.');
        }
        try {
            expect(true, flock($taxLock, LOCK_EX | LOCK_NB), 'Le bilan terminé libère son verrou');
            flock($taxLock, LOCK_UN);
            $GLOBALS['reply'] = '{"error":["EGeneral:Permission denied"]}';
            try {
                \kraken::getAnnualTaxReport('5', true);
                throw new \LogicException('Le refus Kraken doit rester visible.');
            } catch (\RuntimeException $e) {
                expect(true, strpos($e->getMessage(), 'Query ledger entries') !== false,
                    'Les erreurs du calcul ne sont pas masquées par le verrou');
            }
            expect(true, flock($taxLock, LOCK_EX | LOCK_NB), 'Un bilan en erreur libère aussi son verrou');
        } finally {
            fclose($taxLock);
        }
        $jobRequests = [];
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris'));
        $purchaseTime = $now->setDate((int) $now->format('Y'), 1, 1)->setTime(0, 0)->getTimestamp();
        $valuationTime = $now->getTimestamp();
        expect(null, \kraken::getAnnualTaxReportJob('5', '', false), 'La consultation initiale sans bilan ne lance aucune tâche');
        $GLOBALS['reply'] = static function ($url) use (&$jobRequests, $purchaseTime, $valuationTime): string {
            $jobRequests[] = $url;
            $job = \kraken::getAnnualTaxReportJob('5', '', true);
            if ($url === 'https://api.kraken.com/0/private/Ledgers') {
                $body = json_decode($GLOBALS['requestOptions'][CURLOPT_POSTFIELDS], true, 512, JSON_THROW_ON_ERROR);
                $entry = static function (string $refid, int $time, string $type, string $asset, string $amount, string $balance): array {
                    return compact('refid', 'time', 'type', 'asset', 'amount', 'balance') + ['aclass' => 'currency', 'subtype' => '', 'fee' => '0'];
                };
                if (!isset($body['cursor'])) {
                    $joined = \kraken::startAnnualTaxReportJob('5', true);
                    expect('running', $joined['status'], 'Une nouvelle demande rejoint le travail lancé, même pendant un appel Kraken');
                    expect('Bilan fiscal : début de la lecture du registre Kraken.', $joined['progress'] ?? null, 'La lecture du registre est annoncée avant la première page');
                    $ledger = [
                        'receive' => $entry('A', $purchaseTime, 'receive', 'ETH2.S', '1', '1'),
                        'spend' => $entry('A', $purchaseTime, 'spend', 'ZEUR', '-100', '0'),
                    ];
                    $cursor = ['next' => 'next+page='];
                } else {
                    expect('Bilan fiscal : page 1 lue, écritures cumulées : 2.', $job['progress'] ?? null, 'La dernière page lue est consultable sans identifiant de suivi');
                    expect(false, array_key_exists('progress', \kraken::getAnnualTaxReportJob('5', '', false)),
                        'Le détail de progression n’est pas renvoyé pour un autre périmètre');
                    $ledger = ['deposit' => $entry('D', $purchaseTime - 1, 'deposit', 'ZEUR', '100', '100')];
                    $cursor = new \stdClass();
                }
                return json_encode(['error' => [], 'result' => ['ledger' => $ledger, 'cursor' => $cursor, 'count' => null]], JSON_THROW_ON_ERROR);
            }
            if ($url === 'https://api.kraken.com/0/public/AssetPairs') {
                expect('Bilan fiscal : registre complet (pages lues : 2, écritures : 3). Début du calcul annuel et des valorisations.',
                    \kraken::getAnnualTaxReportJob('5', $job['jobId'], true)['progress'] ?? null, 'Le calcul des valorisations est annoncé avec le total des pages');
                return '{"error":[],"result":{"XETHZEUR":{"aclass_base":"currency","base":"XETH","quote":"ZEUR","wsname":"ETH/EUR"}}}';
            }
            if (strpos($url, 'https://api.kraken.com/0/public/Trades?') === 0) {
                parse_str(parse_url($url, PHP_URL_QUERY), $query);
                expect('XETHZEUR', $query['pair'], 'Un solde ETH2.S est valorisé sur le marché de l’ETH');
                return '{"error":[],"result":{"XETHZEUR":[]}}';
            }
            expect(true, strpos($url, 'https://iapi.kraken.com/api/internal/markets/all/market-charts?') === 0,
                'Le graphique historique est le dernier recours après les transactions publiques');
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            expect(['timeframe' => 'all', 'quote_symbol' => 'EUR', 'symbol' => 'ETH'], $query,
                'Le cours de l’actif staké utilise le graphique EUR du sous-jacent reconnu');
            expect(true, in_array('Origin: https://www.kraken.com', $GLOBALS['requestOptions'][CURLOPT_HTTPHEADER], true),
                'Le graphique est appelé avec l’origine du site Kraken, sans clé API');
            $chartTime = (int) floor($valuationTime / 86400) * 86400000;
            return json_encode(['result' => ['data' => ['ETH' => [
                'price' => ['125'],
                'timestamp' => [$chartTime],
            ]]]], JSON_THROW_ON_ERROR);
        };
        $queued = \kraken::startAnnualTaxReportJob('5', true);
        expect('pending', $queued['status'], 'Le lancement HTTP retourne avant de lire le registre');
        expect([], $jobRequests, 'Aucun appel Kraken dans la requête HTTP de lancement');
        expect($queued['jobId'], \kraken::startAnnualTaxReportJob('5', true)['jobId'], 'Les doubles demandes partagent le même identifiant');
        expect(1, count(\cron::$tasks), 'Une seule tâche Jeedom est créée pour les demandes concurrentes');
        expect([
            'jobId' => $queued['jobId'], 'exclusive' => true, 'status' => 'pending', 'taxReportEquipmentId' => null,
        ], \kraken::getAnnualTaxReportJob('5', '', false), 'La consultation initiale signale le travail sans exposer de montants ni confirmer le périmètre');
        try {
            \kraken::startAnnualTaxReportJob('5', false);
            throw new \LogicException('Un autre périmètre ne doit pas réutiliser les montants fiscaux confirmés.');
        } catch (\RuntimeException $e) {
            expect(true, strpos($e->getMessage(), 'une autre confirmation') !== false, 'Le périmètre fiscal de la tâche reste immuable');
        }
        $lastProgress = null;
        \log::$onMessage = static function (string $message) use ($queued, &$lastProgress): void {
            if (strpos($message, 'Bilan fiscal : calcul terminé') === 0) {
                $lastProgress = \kraken::getAnnualTaxReportJob('5', $queued['jobId'], true)['progress'] ?? null;
            }
        };
        try {
            \kraken::runAnnualTaxReportJob(\cron::$tasks[0]->options);
        } finally {
            \log::$onMessage = null;
        }
        expect('Bilan fiscal : cours vérifiés : 1 — actif : ETH, année : ' . $now->format('Y') . ' ; sans cours : 0.', $lastProgress,
            'Le suivi exact contient le nombre de cours vérifiés, l’actif, l’année et les cours manquants');
        $finished = \kraken::getAnnualTaxReportJob('5', $queued['jobId'], true);
        expect('done', $finished['status'], 'Le panneau récupère le résultat du travail en arrière-plan : ' . ($finished['error'] ?? ''));
        expect(100.0, array_sum(array_column($finished['report']['years'], 'deposits')), 'Le résultat conservé contient le bilan calculé');
        expect(125.0, $finished['report']['years'][0]['value'], 'La fenêtre élargie permet une estimation indicative sans cours dans la dernière minute');
        expect('chart', $finished['report']['years'][0]['valueSource'], 'Le rapport identifie la valeur provenant du graphique quotidien');
        expect($finished, \kraken::getAnnualTaxReportJob('5', $queued['jobId'], true), 'Une lecture répétée du résultat ne déclenche aucun calcul');
        expect(null, \kraken::getAnnualTaxReportJob('5', '', false), 'Un bilan terminé n’est pas confondu avec un travail en cours au chargement');
        \kraken::runAnnualTaxReportJob(\cron::$tasks[0]->options);
        expect(8, count($jobRequests), 'Les consultations de progression et un lancement répété ne font aucun appel Kraken supplémentaire');
        try {
            \kraken::getAnnualTaxReportJob('5', $queued['jobId'], false);
            throw new \LogicException('Le suivi ne doit pas exposer un résultat avec un autre périmètre.');
        } catch (\RuntimeException $e) {
            expect(410, $e->getCode(), 'La consultation vérifie aussi la confirmation du périmètre');
        }
        $GLOBALS['reply'] = '{"error":[],"result":{"ledger":{},"cursor":{},"count":null}}';
        $unconfirmed = \kraken::startAnnualTaxReportJob('5', false);
        $wallet->canRead = false;
        \kraken::runAnnualTaxReportJob(\cron::$tasks[1]->options);
        try {
            \kraken::getAnnualTaxReportJob('5', $unconfirmed['jobId'], false);
            throw new \LogicException('Un utilisateur sans droit ne doit pas récupérer le bilan en cache.');
        } catch (\RuntimeException $e) {
            expect(401, $e->getCode(), 'Le droit de lecture est revérifié à chaque consultation');
        } finally {
            $wallet->canRead = true;
        }
        expect('done', \kraken::getAnnualTaxReportJob('5', $unconfirmed['jobId'], false)['status'],
            'La tâche Jeedom fonctionne sans session utilisateur dans le processus CLI');
        $failed = \kraken::startAnnualTaxReportJob('5', true);
        $GLOBALS['reply'] = '{"error":["EGeneral:Permission denied"]}';
        \kraken::runAnnualTaxReportJob(\cron::$tasks[2]->options);
        $failure = \kraken::getAnnualTaxReportJob('5', $failed['jobId'], true);
        expect('error', $failure['status'], 'Le worker conserve les erreurs pour le panneau');
        expect(true, strpos($failure['error'], 'Query ledger entries') !== false, 'Le motif réel reste affichable');
        $stalled = \kraken::startAnnualTaxReportJob('5', true);
        \cache::$values['kraken::taxReportJob::5']['startedAt'] -= 121;
        expect('error', \kraken::getAnnualTaxReportJob('5', $stalled['jobId'], true)['status'],
            'Une tâche qui ne démarre pas termine le suivi avec une erreur explicite');
        \cron::$failRun = true;
        try {
            \kraken::startAnnualTaxReportJob('5', true);
            throw new \LogicException('Un échec de lancement ne doit pas laisser un état en cours.');
        } catch (\RuntimeException $e) {
            expect('Échec du lancement de la tâche Jeedom.', $e->getMessage(), 'L’échec du lancement est transmis au panneau');
            expect('error', \cache::$values['kraken::taxReportJob::5']['status'], 'La tâche non lancée ne reste pas en attente');
        } finally {
            \cron::$failRun = false;
        }
        require_once __DIR__ . '/../plugin_info/install.php';
        $otherPluginTask = new \cron();
        $otherPluginTask->setClass('otherPlugin');
        $otherPluginTask->setFunction('runAnnualTaxReportJob');
        $otherPluginTask->save();
        $otherKrakenTask = new \cron();
        $otherKrakenTask->setClass('kraken');
        $otherKrakenTask->setFunction('otherFunction');
        $otherKrakenTask->save();
        \cache::$values['kraken::taxReportJob::2'] = $finished;
        foreach (['kraken_install', 'kraken_update', 'kraken_remove'] as $hook) {
            $interrupted = \kraken::startAnnualTaxReportJob('5', true);
            $task = \cron::$tasks[count(\cron::$tasks) - 1];
            if ($hook === 'kraken_update') {
                \cache::$values['kraken::taxReportJob::5']['status'] = 'running';
            }
            $hook();
            expect(true, $task->removed && $task->halted, 'Le hook ' . $hook . ' arrête la tâche avant de la supprimer');
            expect('error', \kraken::getAnnualTaxReportJob('5', $interrupted['jobId'], true)['status'],
                'Le suivi ne reste pas bloqué après ' . $hook);
            expect(false, $otherPluginTask->removed || $otherKrakenTask->removed, 'Le nettoyage reste limité aux tâches fiscales Kraken');
            expect($finished, \cache::$values['kraken::taxReportJob::2'], 'Un bilan terminé reste récupérable après le nettoyage');
            $hook();
        }
        \kraken::startAnnualTaxReportJob('5', true);
        $task = \cron::$tasks[count(\cron::$tasks) - 1];
        $task->failRemove = true;
        try {
            \kraken_update();
            throw new \LogicException('Une tâche impossible à arrêter doit faire échouer le nettoyage.');
        } catch (\RuntimeException $e) {
            expect('Impossible d’arrêter la tâche de test.', $e->getMessage(), 'Le hook ne masque pas un arrêt en échec');
            expect('pending', \cache::$values['kraken::taxReportJob::5']['status'], 'Un arrêt en échec ne prétend pas avoir nettoyé le suivi');
        } finally {
            $task->failRemove = false;
            \kraken_update();
        }
    } finally {
        if (is_file($nonceFile)) {
            unlink($nonceFile);
        }
        if (isset($taxLockFile) && is_file($taxLockFile)) {
            unlink($taxLockFile);
        }
        if (is_file(\jeedom::$tmpFolder . '/tax-job-5.lock')) {
            unlink(\jeedom::$tmpFolder . '/tax-job-5.lock');
        }
        if (is_file(\jeedom::$tmpFolder . '/tax-job-2.lock')) {
            unlink(\jeedom::$tmpFolder . '/tax-job-2.lock');
        }
        rmdir(\jeedom::$tmpFolder);
    }
    expect([
        'https://api.kraken.com/0/private/GetWebSocketsToken',
        'https://api.kraken.com/0/private/Balance',
    ], $requests, 'Un seul relevé WebSocket partagé, et un appel REST pour le portefeuille dû');
    expect(null, $source->getCmd('info', 'last_refresh'), 'La valorisation ne rafraîchit pas un portefeuille hors horaire');
    expect('0.5', $wallet->getCmd('info', 'balance:BTC')->value ?? null, 'Le portefeuille dû actualise son solde REST');
    expect(1, $wallet->getCmd('info', 'balance:BTC')->getIsHistorized(), 'Un nouveau solde est historisé par défaut');
    expect([1548.0, 1548.0], [
        $valuationA->getCmd('info', 'valuation_total')->value ?? null,
        $valuationB->getCmd('info', 'valuation_total')->value ?? null,
    ], 'Les deux valorisations dues utilisent le même relevé');
    $parts = array_map(static function ($asset) use ($allocation) {
        return $allocation->getCmd('info', 'allocation:' . $asset)->value;
    }, ['DOT', 'ETH', 'SOL']);
    expect(true, abs(array_sum($parts) - 100.0) < 0.000001, 'Le cron calcule les parts sur le relevé partagé');

    $renderPanel = static function (array $params = []): string {
        $GLOBALS['panelParams'] = $params;
        ob_start();
        try {
            require __DIR__ . '/../desktop/php/krakenPanel.php';
            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    };
    $GLOBALS['panelConnected'] = false;
    try {
        $renderPanel();
        throw new \LogicException('Un visiteur non connecté ne doit pas voir le panneau.');
    } catch (\Exception $e) {
        expect(true, strpos($e->getMessage(), '401') !== false, 'Le panneau exige une session Jeedom');
    }
    $GLOBALS['panelConnected'] = true;
    expect(false, strpos($renderPanel(), 'data-history=') !== false, 'Le panneau ne charge pas de graphique sans activation');
    \config::$panelEnabled = true;
    $valuationA->config['walletId'] = '5';
    $valuationA->getCmd('info', 'valuation_total')->id = 101;
    $valuationA->getCmd('info', 'valuation:DOT')->id = 102;
    $valuationA->getCmd('info', 'valuation:ETH')->id = 105;
    $valuationA->getCmd('info', 'valuation:DOT')->event(50);
    $valuationA->getCmd('info', 'valuation:ETH')->event(1200);
    $valuationA->getCmd('info', 'valuation:SOL')->setIsHistorized(0);
    $wallet->getCmd('info', 'balance:BTC')->id = 103;
    $allocation->getCmd('info', 'allocation:DOT')->id = 104;
    $allocation->getCmd('info', 'allocation:ETH')->setIsVisible(0);
    $allocation->getCmd('info', 'allocation:SOL')->setIsHistorized(0);
    $valuationB->canRead = false;
    $panel = $renderPanel(['valuation' => '3']);
    expect(true, strpos($panel, 'href="#krakenPanelTax"') !== false
        && strpos($panel, 'nav-primary kraken-panel-tabs') !== false
        && strpos($panel, 'fas fa-chart-line') !== false
        && strpos($panel, 'far fa-file-alt') !== false
        && strpos($panel, 'data-tax-form') !== false
        && strpos($panel, 'www.impots.gouv.fr/formulaire/2086/') !== false,
        'Le panneau propose un onglet fiscal avec la notice officielle');
    $coreUi = strpos($panel, 'file=desktop/common/js/ui.js');
    $panelJs = strpos($panel, 'file=plugins/kraken/desktop/js/krakenPanel.js');
    expect(true, $coreUi !== false && $panelJs !== false && $coreUi < $panelJs,
        'Le panneau charge le gestionnaire natif de l’historique avant son script, même en accès direct');
    preg_match_all('/<section[^>]*data-history="([^"]+)"[^>]*>(.*?)<\/section>/s', $panel, $sections, PREG_SET_ORDER);
    $panelCommands = [];
    foreach ($sections as [, $key, $content]) {
        preg_match_all('/value="([0-9]+)"/', $content, $matches);
        $panelCommands[$key] = $matches[1];
        $stacked = in_array($key, ['values', 'shares'], true);
        preg_match('/data-history-chart style="height: ([0-9]+)px;"/', $content, $height);
        expect($stacked ? 480 : 240, (int) ($height[1] ?? 0), 'Hauteur du graphique ' . $key);
        if ($stacked) {
            expect(false, strpos($content, '<select') !== false, 'Les aires empilées chargent tous les actifs sans sélecteur');
        }
    }
    expect(2, substr_count($panel, 'data-history-stacked'), 'Seuls les historiques de valeur et de parts sont empilés');
    expect([
        'total' => ['101'], 'values' => ['105', '102'], 'shares' => ['104'],
        'values-individual' => ['105', '102'], 'shares-individual' => ['104'], 'balances' => ['103'],
    ],
        $panelCommands, 'Les courbes utilisent les commandes visibles et historisées des équipements liés');
    expect(true, strpos($panel, '>Valeur ETH (1200 EUR)</option>') !== false,
        'Le sélecteur indique la dernière valeur et son unité entre parenthèses');
    expect(true, strpos($panel, '>Solde BTC (0.5 BTC)</option>') !== false,
        'Le sélecteur des soldes indique aussi la dernière valeur');
    $valuationA->getCmd('info', 'valuation:ETH')->event(null);
    $withoutValue = $renderPanel(['valuation' => '3']);
    expect(1, preg_match('/data-history="values-individual".*?value="102".*?value="105">Valeur ETH \(Valeur indisponible\)/s', $withoutValue),
        'Un actif sans dernière valeur est proposé en dernier, sans inventer de valeur');
    expect(true, strpos($panel, '"selector":"#krakenPanelAllocation .kraken-allocation-chart"') !== false,
        'Le panneau affiche l’anneau même si le widget de l’équipement est désactivé');
    expect(false, strpos($panel, '<option value="4"') !== false, 'Une valorisation sans droit de lecture est omise');
    $wallet->canRead = false;
    expect(true, strpos($renderPanel(), 'Le portefeuille source est indisponible.') !== false,
        'La lecture de la valorisation ne donne pas accès aux soldes du portefeuille source');
    expect(2, count($requests), 'Consulter le panneau ne lance aucun appel à Kraken');
    try {
        \kraken::getAnnualTaxReport('5', true);
        throw new \LogicException('Un portefeuille sans droit de lecture ne doit pas exposer son registre.');
    } catch (\RuntimeException $e) {
        expect(401, $e->getCode(), 'Les droits de lecture s’appliquent aussi au bilan fiscal');
    }

    $symbols = ['BTC', 'ETH', 'NEW-ASSET', 'USD'];
    $GLOBALS['status'] = 200;
    $GLOBALS['reply'] = json_encode(['components' => [
        ['id' => 'funding', 'name' => 'Digital Currency Funding', 'group' => true],
        ['id' => 'payments', 'name' => 'Payment Methods', 'group' => true],
        ['group_id' => 'funding', 'name' => 'Nouvel actif (NEW-ASSET) - Ethereum'],
        ['group_id' => 'funding', 'name' => 'Nouvel actif (NEW-ASSET) - Solana'],
        ['group_id' => 'funding', 'name' => 'Nouveau libellé (ETH)'],
        ['group_id' => 'funding', 'name' => 'Autre actif (BTC)'],
        ['group_id' => 'funding', 'name' => 'Bitcoin (BTC)'],
        ['group_id' => 'payments', 'name' => 'US Dollar (USD) - Domestic'],
        ['group_id' => 'institutional', 'name' => 'Faux actif (NOT-ASSET)'],
        ['group_id' => 'funding', 'name' => '<i>Invalide</i> (INVALID)'],
    ]], JSON_THROW_ON_ERROR);
    $list = CurrencyNames::describe($symbols);
    expect($symbols, $list['symbols'], 'Les codes sélectionnables ne dépendent pas des libellés');
    expect(['NEW-ASSET' => 'Nouvel actif', 'ETH' => 'Nouveau libellé', 'USD' => 'US Dollar'],
        (array) $list['names'], 'Seuls les noms valides et non ambigus sont proposés');
    expect('https://status.kraken.com/api/v2/components.json', $GLOBALS['requestUrl'], 'Mise à jour par l’API publique de statut');
    expect(false, isset($GLOBALS['requestOptions'][CURLOPT_HTTPHEADER]), 'Aucune clé API n’est envoyée');

    $GLOBALS['reply'] = json_encode(['components' => [
        ['id' => 'funding', 'name' => 'Digital Currency Funding', 'group' => true],
        ['group_id' => 'funding', 'name' => 'Ethereum (ETH)'],
    ]], JSON_THROW_ON_ERROR);
    expect(['ETH' => 'Ethereum'], (array) CurrencyNames::describe($symbols)['names'], 'Chaque chargement lit les libellés actuels');

    \log::$messages = [];
    $GLOBALS['status'] = 503;
    expect(['symbols' => $symbols, 'names' => null], CurrencyNames::describe($symbols), 'La liste reste utilisable si le statut est indisponible');
    expect([['kraken', 'warning', 'Kraken a répondu avec le statut HTTP : 503']], \log::$messages, 'L’échec des libellés est journalisé');

    echo "Tests Kraken OK.\n";
}
