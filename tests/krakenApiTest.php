<?php

namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }

    function __($message, $file) {
        return $message;
    }
}

namespace Jeedom\Kraken {
    require_once __DIR__ . '/../core/class/krakenApi.class.php';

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

    echo "Tests Kraken OK.\n";
}
