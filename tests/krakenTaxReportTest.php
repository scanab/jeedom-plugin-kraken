<?php

use Jeedom\Kraken\TaxReport;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../core/class/krakenTaxReport.class.php';

function __($message, $file) {
    return $message;
}

function expect($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': ' . var_export($actual, true));
    }
}

function movement(string $date, string $refid, string $type, string $asset, string $amount, string $balance, string $fee = '0'): stdClass
{
    return (object) [
        'time' => (new DateTimeImmutable($date))->getTimestamp(),
        'refid' => $refid, 'type' => $type, 'subtype' => '', 'aclass' => 'currency',
        'asset' => $asset, 'amount' => $amount, 'balance' => $balance, 'fee' => $fee,
    ];
}

$ledger = array_reverse([
    movement('2024-12-01T10:00:00Z', 'D', 'deposit', 'ZEUR', '2000', '2000'),
    movement('2024-12-01T10:01:00Z', 'A', 'spend', 'ZEUR', '-1000', '1000'),
    movement('2024-12-01T10:01:00Z', 'A', 'receive', 'XXBT', '1', '1'),
    movement('2024-12-01T10:02:00Z', 'B', 'trade', 'ZEUR', '-500', '500'),
    movement('2024-12-01T10:02:00Z', 'B', 'trade', 'XETH', '1', '1'),
    movement('2024-12-31T23:00:00Z', 'C', 'trade', 'XXBT', '-0.2', '0.8'),
    movement('2024-12-31T23:00:00Z', 'C', 'trade', 'ZEUR', '310', '805', '5'),
    movement('2026-03-01T10:00:00Z', 'E', 'trade', 'XXBT', '-0.8', '0'),
    movement('2026-03-01T10:00:00Z', 'E', 'trade', 'ZEUR', '800', '1595', '10'),
]);
$date = new DateTimeImmutable('2026-03-02T10:00:00Z');
$price = static function (string $asset, float $time): ?float {
    return $asset === 'XETH' ? ($time < strtotime('2026-01-01T00:00:00Z') ? 450.0 : 200.0) : 1000.0;
};
[$current, $previous, $first] = TaxReport::summarize($ledger, $date, true, $price)['years'];
expect([2024, 'noSales', 2000.0, 1500.0], [$first['year'], $first['status'], $first['deposits'], $first['purchases']],
    'L’achat instantané est consolidé et la frontière annuelle est en heure de Paris');
expect(['01/01/2025 00:00:00', 'exempt', 305.0, 2000.0, 232.5, 72.5], [
    $previous['sales'][0]['date'], $previous['status'], $previous['proceeds'], $previous['sales'][0]['portfolio'],
    $previous['recovered'], $previous['gain'],
], 'Le seuil est inclusif et les frais ne réduisent pas le ratio du capital');
$above = array_map(static function (stdClass $entry): stdClass {
    if ($entry->refid === 'C' && $entry->asset === 'ZEUR') {
        $entry = clone $entry;
        $entry->fee = '4.99';
        $entry->balance = '805.01';
    }
    return $entry;
}, array_slice($ledger, 2));
expect('profit', TaxReport::summarize($above, $date, true, $price)['years'][1]['status'],
    'Un centime au-dessus du seuil remet toutes les cessions de l’année dans le calcul');
expect(['loss', true, -224.0, 253.5, 200.0], [
    $current['status'], $current['provisional'], round($current['gain'], 2), round($current['basis'], 2), $current['value'],
], 'Une cession exonérée consomme du capital reporté et la perte reste dans son année');

$missing = TaxReport::summarize($ledger, $date, true, static function (string $asset, float $time) use ($price): ?float {
    return $time === (float) strtotime('2024-12-31T23:00:00Z') && $asset === 'XETH' ? null : $price($asset, $time);
})['years'];
expect(['incomplete', 'incomplete', null, 790.0], [$missing[0]['status'], $missing[1]['status'], $missing[0]['gain'], $missing[0]['proceeds']],
    'Un cours historique manquant bloque aussi le capital des années suivantes, pas les ventes repérées');

$scope = TaxReport::summarize($ledger, $date, false, $price)['years'][0];
expect(['unconfirmed', null, null, 200.0], [$scope['status'], $scope['gain'], $scope['sales'][0]['basis'], $scope['value']],
    'Le suivi Kraken reste disponible sans présenter un report fiscal non vérifiable');

$external = $ledger;
array_unshift($external, movement('2026-03-01T11:00:00Z', 'F', 'deposit', 'XXBT', '2', '2'));
$result = TaxReport::summarize($external, $date, true, $price)['years'];
expect(['incomplete', null, 'exempt'], [$result[0]['status'], $result[0]['gain'], $result[1]['status']],
    'Un dépôt crypto bloque l’année concernée, sans effacer le calcul des années antérieures');

echo "Bilan fiscal : OK\n";
