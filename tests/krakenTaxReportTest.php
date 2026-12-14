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
$spotLedger = array_map(static function (stdClass $entry): stdClass {
    $entry = clone $entry;
    if ($entry->type === 'trade') {
        $entry->subtype = 'tradespot';
    }
    return $entry;
}, $ledger);
expect(TaxReport::summarize($ledger, $date, true, $price), TaxReport::summarize($spotLedger, $date, true, $price),
    'Le sous-type Kraken tradespot conserve les achats, les ventes et les résultats fiscaux des échanges au comptant');
foreach (['margin', 'trademargin', 'unknown'] as $subtype) {
    $unsupportedLedger = array_map(static function (stdClass $entry) use ($subtype): stdClass {
        $entry = clone $entry;
        if ($entry->refid === 'B') {
            $entry->subtype = $subtype;
        }
        return $entry;
    }, $spotLedger);
    expect('incomplete', TaxReport::summarize($unsupportedLedger, $date, true, $price)['years'][0]['status'],
        'La prise en charge de tradespot ne doit accepter ni la marge ni un sous-type inconnu');
}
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

$scope = TaxReport::summarize($ledger, $date, false, $price, null, [], [], true)['years'][0];
expect(['unconfirmed', null, null, 200.0], [$scope['status'], $scope['gain'], $scope['sales'][0]['basis'], $scope['value']],
    'Le suivi Kraken reste disponible sans présenter un report fiscal non vérifiable');
expect([
    ['XETH' => 1.0],
    ['XETH' => 1.0, 'XXBT' => 0.8],
    1000.0,
    null,
], [$scope['composition'], $scope['sales'][0]['composition'], $scope['sales'][0]['walletValue'], $scope['sales'][0]['portfolio']],
    'La composition crypto et la valorisation avant cession restent distinctes des données fiscales non confirmées');

$external = $ledger;
array_unshift($external, movement('2026-03-01T11:00:00Z', 'F', 'deposit', 'XXBT', '2', '2'));
$externalReport = TaxReport::summarize($external, $date, true, $price);
$result = $externalReport['years'];
expect(['incomplete', null, 'exempt', [], true], [$result[0]['status'], $result[0]['gain'], $result[1]['status'],
    $externalReport['problemTransactions'], strpos($result[0]['reason'] ?? '', 'contrepartie externe') !== false],
    'Un dépôt crypto reconnu reste à vérifier fiscalement sans effacer le calcul des années antérieures');

array_unshift($external, movement('2026-03-01T11:01:00Z', 'G', 'withdrawal', 'XXBT', '-0.5', '1.4999', '0.0001'));
array_unshift($external, movement('2026-03-01T11:02:00Z', 'H', 'deposit', 'ZUSD', '20', '20'));
$report = TaxReport::summarize($external, $date, true, $price);
expect([
    ['date' => '01/03/2026 12:01:00', 'type' => 'withdrawal', 'asset' => 'XXBT', 'amount' => 0.5, 'fee' => 0.0001],
    ['date' => '01/03/2026 12:00:00', 'type' => 'deposit', 'asset' => 'XXBT', 'amount' => 2.0, 'fee' => 0.0],
], $report['cryptoTransfers'], 'Les dépôts et retraits crypto sont listés séparément des mouvements EUR, USD et des échanges');

$toStaking = movement('2026-03-01T11:00:00Z', 'STAKE', 'transfer', 'XETH', '-0.5', '0.5');
$toStaking->subtype = 'spottostaking';
$stakedCredit = movement('2026-03-01T11:00:01Z', 'STAKE', 'transfer', 'XETH.B', '0.5', '0.5');
$stakedCredit->subtype = 'stakingfromspot';
$stakingReward = movement('2026-03-01T11:01:00Z', 'REWARD', 'earn', 'ETH2.S', '0.000000000000000001', '0.000000000000000001');
$stakingReward->subtype = 'reward';
$stakingReport = TaxReport::summarize(array_merge([$stakingReward, $stakedCredit, $toStaking], $ledger), $date, true, $price);
expect([], $stakingReport['problemTransactions'], 'Un transfert apparié et une récompense reconnue ne bloquent pas le bilan');
expect([
    ['year' => 2026, 'provisional' => true, 'asset' => 'ETH', 'count' => 1, 'amount' => '0.000000000000000001'],
], $stakingReport['stakingRewards'], 'La récompense Earn est comptée sous la crypto sous-jacente, sans les transferts');
expect([
    ['date' => '01/03/2026 12:00:01', 'year' => 2026, 'asset' => 'ETH', 'amount' => '0.5',
        'debitAsset' => 'XETH', 'creditAsset' => 'XETH.B'],
], $stakingReport['stakingTransfers'], 'Le transfert apparié est visible sans être assimilé à une cession');

$unmatchedStakeDebit = clone $toStaking;
$unmatchedStakeCredit = clone $stakedCredit;
$unmatchedStakeCredit->refid = 'OTHER-STAKE-REF';
$unmatchedStakeCredit->subtype = '';
$unmatchedStakeCredit->time = $unmatchedStakeDebit->time + 0.25;
$unmatchedStakeReport = TaxReport::summarize(
    array_merge([$stakingReward, $unmatchedStakeCredit, $unmatchedStakeDebit], $ledger), $date, true, $price
);
expect([[], 2], [$unmatchedStakeReport['stakingTransfers'], count($unmatchedStakeReport['problemTransactions'])],
    'Sans sous-types complémentaires, deux écritures de fractions de seconde différentes restent à vérifier');

$mismatchedStakeCredit = clone $stakedCredit;
$mismatchedStakeCredit->time = $toStaking->time;
$mismatchedStakeCredit->amount = '0.500000000000000001';
$mismatchedStakeCredit->balance = '0.500000000000000001';
$mismatchedStakeReport = TaxReport::summarize(
    array_merge([$stakingReward, $mismatchedStakeCredit, $toStaking], $ledger), $date, true, $price
);
expect([[], 2], [$mismatchedStakeReport['stakingTransfers'], count($mismatchedStakeReport['problemTransactions'])],
    'Des quantités différentes ne sont pas traitées comme un transfert équilibré');

$legacySpotHistory = [
    movement('2024-02-01T09:00:00Z', 'D', 'deposit', 'ZEUR', '300', '300'),
    movement('2024-02-01T09:01:00Z', 'BUY-FLR', 'trade', 'ZEUR', '-100', '200'),
    movement('2024-02-01T09:01:00Z', 'BUY-FLR', 'trade', 'FLR', '30', '30'),
    movement('2024-02-01T09:02:00Z', 'BUY-ETH', 'trade', 'ZEUR', '-100', '100'),
    movement('2024-02-01T09:02:00Z', 'BUY-ETH', 'trade', 'XETH', '1', '1'),
    movement('2024-02-01T09:03:00Z', 'BUY-SOL', 'trade', 'ZEUR', '-100', '0'),
    movement('2024-02-01T09:03:00Z', 'BUY-SOL', 'trade', 'SOL', '1', '1'),
];
$legacyStakeHistory = $legacySpotHistory;
foreach ([
    ['FLR', 'FLR.S', '25', '5', '25', '08', '09:20:13', '09:21:23'],
    ['XETH', 'ETH2.S', '0.5', '0.5', '0.5', '10', '13:48:49', '13:48:46'],
    ['XETH', 'ETH2.S', '0.0004', '0.4996', '0.5004', '26', '03:38:58', '03:38:55'],
    ['SOL', 'SOL03.S', '0.2', '0.8', '0.2', '28', '20:25:09', '20:25:32'],
] as [$spot, $staked, $amount, $spotBalance, $stakedBalance, $day, $debitTime, $creditTime]) {
    $debit = movement("2024-02-{$day}T{$debitTime}Z", 'OUT-' . $day, 'transfer', $spot, '-' . $amount, $spotBalance);
    $credit = movement("2024-02-{$day}T{$creditTime}Z", 'IN-' . $day, 'transfer', $staked, $amount, $stakedBalance);
    $debit->subtype = 'spottostaking';
    $credit->subtype = 'stakingfromspot';
    array_push($legacyStakeHistory, $debit, $credit);
}
$legacyStakeReport = TaxReport::summarize(array_reverse($legacyStakeHistory), $date, true, $price);
expect([[], ['FLR', 'ETH', 'ETH', 'SOL']], [$legacyStakeReport['problemTransactions'], array_column($legacyStakeReport['stakingTransfers'], 'asset')],
    'Les quatre formes historiques se rapprochent sans refid commun, y compris quand le crédit ETH2.S précède le débit XETH');

[$legacySolDebit, $legacySolCredit] = array_map(static function (stdClass $entry): stdClass {
    return clone $entry;
}, array_slice($legacyStakeHistory, -2));
$legacySolCredit->time = $legacySolDebit->time + 120;
$solSale = [
    movement('2024-02-28T20:25:20Z', 'SALE-SOL', 'trade', 'SOL', '-0.5', '0.3'),
    movement('2024-02-28T20:25:20Z', 'SALE-SOL', 'trade', 'ZEUR', '400', '400'),
];
$inFlightReport = TaxReport::summarize(array_reverse(array_merge($legacySpotHistory, [$legacySolDebit], $solSale, [$legacySolCredit])),
    $date, true, static function (string $asset): ?float { return $asset === 'SOL' ? 800.0 : 100.0; });
expect([[], 1, 3900.0], [$inFlightReport['problemTransactions'], count($inFlightReport['stakingTransfers']),
    $inFlightReport['years'][2]['sales'][0]['portfolio']],
    'Le délai maximal est inclus et une cession entre les deux écritures ne perd pas la quantité en transfert');

$legacySolCredit->time += 0.25;
$lateReport = TaxReport::summarize(array_reverse(array_merge($legacySpotHistory, [$legacySolDebit, $legacySolCredit])), $date, true, $price);
expect([[], 2], [$lateReport['stakingTransfers'], count($lateReport['problemTransactions'])],
    'Un crédit au-delà de deux minutes ne peut pas être rapproché sans refid commun');

$otherSolCredit = clone $legacySolCredit;
$legacySolCredit->time = $legacySolDebit->time + 20;
$otherSolCredit->time = $legacySolDebit->time + 30;
$otherSolCredit->refid = 'OTHER-CREDIT';
$otherSolCredit->balance = '0.4';
$ambiguousLegacy = TaxReport::summarize(
    array_reverse(array_merge($legacySpotHistory, [$legacySolDebit, $legacySolCredit, $otherSolCredit])), $date, true, $price
);
expect([[], array_fill(0, 3, 'Transfert non rapproché : plusieurs contreparties de staking dans le délai autorisé')],
    [$ambiguousLegacy['stakingTransfers'], array_column($ambiguousLegacy['problemTransactions'], 'reason')],
    'Une contrepartie potentielle n’est pas retenue si elle ou l’autre écriture a plusieurs candidats');

$delistingBase = [
    movement('2025-03-01T10:00:00Z', 'EUR', 'deposit', 'ZEUR', '100', '100'),
    movement('2025-03-01T10:01:00Z', 'BUY', 'trade', 'ZEUR', '-100', '0'),
    movement('2025-03-01T10:01:00Z', 'BUY', 'trade', 'USDT', '0.0005115', '0.0005115'),
    movement('2025-03-01T10:02:00Z', 'F-OUT', 'transfer', 'USDT', '-0.00051', '0.0000015'),
    movement('2025-03-01T10:02:00Z', 'F-IN', 'transfer', 'USDT.F', '0.00051', '0.00051'),
];
$delistingEntries = [
    movement('2025-03-31T18:54:05+02:00', 'CONVERT-OUT-1', 'transfer', 'USDT.F', '-0.00051', '0'),
    movement('2025-04-01T08:13:03+02:00', 'CONVERT-IN-1', 'transfer', 'USDC', '0.00050969', '0.00050969'),
    movement('2025-04-09T12:56:56+02:00', 'CONVERT-OUT-2', 'transfer', 'USDT', '-0.0000015', '0'),
    movement('2025-04-09T16:44:17+02:00', 'CONVERT-IN-2', 'transfer', 'USDC', '0.0000015', '0.00051119'),
];
foreach ($delistingEntries as $entry) {
    $entry->subtype = 'delistingconversion';
}
$delistingDate = new DateTimeImmutable('2025-05-01T10:00:00Z');
$delistingQuote = static function (): ?float { return 1.0; };
$renderCredit = movement('2024-08-06T13:06:07Z', 'NEW-RENDER', 'transfer', 'RENDER', '1.9', '1.9');
$renderDebit = movement('2024-08-15T17:22:32Z', 'OLD-RNDR', 'transfer', 'RNDR', '-1.900', '0');
$renderCredit->subtype = $renderDebit->subtype = 'spotfromfutures';
$renderOpening = [
    movement('2024-07-01T10:00:00Z', 'D', 'deposit', 'ZEUR', '10', '10'),
    movement('2024-07-01T10:01:00Z', 'T', 'trade', 'ZEUR', '-10', '0'),
    movement('2024-07-01T10:01:00Z', 'T', 'trade', 'RNDR', '1.9', '1.9'),
];
$renderReport = TaxReport::summarize(array_reverse(array_merge($renderOpening, [$renderCredit, $renderDebit])),
    $delistingDate, true, $delistingQuote);
expect([1, [], ['RENDER' => 1.9], 10.0], [count($renderReport['delistingConversions']), $renderReport['problemTransactions'],
    $renderReport['years'][1]['composition'], $renderReport['years'][1]['basis']],
    'La migration RNDR vers RENDER reste neutre même lorsque le crédit précède le débit de neuf jours');
$renderCredit->amount = $renderCredit->balance = '1.91';
$renderReport = TaxReport::summarize(array_reverse(array_merge($renderOpening, [$renderCredit, $renderDebit])),
    $delistingDate, true, $delistingQuote);
expect([[], 2], [$renderReport['delistingConversions'], count($renderReport['problemTransactions'])],
    'La règle 1:1 de RENDER ne réutilise pas la tolérance de montant des stablecoins');
$renderCredit->amount = $renderCredit->balance = '1.9';
$duplicateRender = clone $renderCredit;
$duplicateRender->refid = 'OTHER-RENDER';
$duplicateRender->balance = '3.8';
$renderReport = TaxReport::summarize(array_reverse(array_merge($renderOpening, [$renderCredit, $duplicateRender, $renderDebit])),
    $delistingDate, true, $delistingQuote);
expect([], $renderReport['delistingConversions'], 'Une deuxième contrepartie possible empêche le rapprochement RNDR');

$feeOpening = [
    movement('2024-02-26T13:06:28Z', 'D', 'deposit', 'ZEUR', '10', '10'),
    movement('2024-02-26T13:07:28Z', 'T', 'trade', 'ZEUR', '-10', '0'),
    movement('2024-02-26T13:07:28Z', 'T', 'trade', 'DOT', '2', '1.99', '0.01'),
];
$feeReport = TaxReport::summarize(array_reverse($feeOpening), $delistingDate, true, $delistingQuote);
expect([[], 10.0, ['DOT' => 1.99]], [$feeReport['problemTransactions'], $feeReport['years'][1]['basis'],
    $feeReport['years'][1]['composition']], 'Un achat EUR conserve son coût effectivement payé et ses quantités nettes de frais');
$feeReport = TaxReport::summarize(array_reverse(array_merge($feeOpening, [
    movement('2024-03-01T12:00:00Z', 'SWAP', 'spend', 'DOT', '-1', '0.99'),
    movement('2024-03-01T12:00:00Z', 'SWAP', 'receive', 'XXBT', '0.001', '0.00099', '0.00001'),
    movement('2024-03-01T12:00:00Z', 'DUST', 'trade', 'DOT', '-0.00000069', '0.98999931'),
])), $delistingDate, true, $delistingQuote);
expect([1, '0.00001', 1, [], 'incomplete', null], [count($feeReport['fiscalReview']),
    $feeReport['fiscalReview'][0]['movements'][1]['fee'], count($feeReport['problemTransactions']),
    $feeReport['years'][1]['sales'], $feeReport['years'][1]['status'], $feeReport['years'][1]['basis']],
    'Les frais du swap sont présentés séparément sans créer une cession en euros ni écarter un micro-débit isolé');

$settlementDebit = movement('2018-04-27T15:30:30Z', 'SETTLEMENT', 'settled', 'ZEUR', '-9', '1');
$settlementCredit = movement('2018-04-27T15:30:30Z', 'SETTLEMENT', 'settled', 'XXMR', '0.04', '0.04');
$settlementLedger = [movement('2018-04-27T15:00:00Z', 'D', 'deposit', 'ZEUR', '10', '10'), $settlementDebit, $settlementCredit];
$settlementDate = new DateTimeImmutable('2019-01-02');
$settlementReport = TaxReport::summarize(array_reverse($settlementLedger), $settlementDate, true, $delistingQuote, null, [], [], false, true);
expect([1, [], 0.0, [], ['XXMR' => 0.04], 'incomplete'], [count($settlementReport['fiscalReview']),
    $settlementReport['problemTransactions'], $settlementReport['years'][1]['purchases'], $settlementReport['marginSummary'],
    $settlementReport['years'][1]['composition'], $settlementReport['years'][0]['status']],
    'Un règlement de position reconnu ne devient ni achat Spot ni perte sur marge');
$settlementCredit->refid = 'OTHER';
$settlementReport = TaxReport::summarize(array_reverse($settlementLedger), $settlementDate, true, $delistingQuote, null, [], [], false, true);
expect([[], 2], [$settlementReport['fiscalReview'], count($settlementReport['problemTransactions'])],
    'Un règlement ne se rapproche pas par l’heure seule');

$delistingReport = TaxReport::summarize(array_reverse(array_merge($delistingBase, $delistingEntries)),
    $delistingDate, true, $delistingQuote);
expect([[], 2, 100.0, 'noSales', 0.0, 0.0], [
    $delistingReport['problemTransactions'], count($delistingReport['delistingConversions']),
    $delistingReport['years'][0]['basis'], $delistingReport['years'][0]['status'],
    $delistingReport['years'][0]['proceeds'], $delistingReport['years'][0]['gain'],
], 'Les deux conversions de la capture sont des échanges crypto-crypto sans nouveau coût ni cession EUR');
expect([
    ['date' => '09/04/2025 16:44:17', 'debitAsset' => 'USDT', 'creditAsset' => 'USDC',
        'debitAmount' => '0.0000015', 'creditAmount' => '0.0000015'],
    ['date' => '01/04/2025 08:13:03', 'debitAsset' => 'USDT.F', 'creditAsset' => 'USDC',
        'debitAmount' => '0.00051', 'creditAmount' => '0.00050969'],
], $delistingReport['delistingConversions'], 'Les montants différents restent affichés séparément, sans assimiler USDT et USDC au même actif');

foreach (['fee', 'amount', 'precision', 'delay', 'subtype', 'asset', 'credit-alias', 'debit-alias', 'ambiguity'] as $case) {
    $entries = array_map(static function (stdClass $entry): stdClass { return clone $entry; }, array_slice($delistingEntries, 0, 2));
    switch ($case) {
        case 'fee': $entries[0]->fee = '0.00000001'; break;
        case 'amount': $entries[1]->amount = $entries[1]->balance = '0.0005'; break;
        case 'precision': $entries[1]->amount = $entries[1]->balance = '0.000504899999999999999999'; break;
        case 'delay': $entries[1]->time = $entries[0]->time + 86400.01; break;
        case 'subtype': $entries[1]->subtype = ''; break;
        case 'asset': $entries[1]->asset = 'DAI'; break;
        case 'credit-alias': $entries[1]->asset = 'USDC.F'; break;
        case 'debit-alias': $entries[0]->asset = 'USDT.S'; break;
        case 'ambiguity':
            $extra = clone $entries[1];
            $extra->refid = 'OTHER-CREDIT';
            $extra->time++;
            $extra->balance = '0.00101938';
            $entries[] = $extra;
            break;
    }
    $report = TaxReport::summarize(array_reverse(array_merge($delistingBase, $entries)),
        $delistingDate, true, $delistingQuote);
    expect([[], 'incomplete'], [$report['delistingConversions'], $report['years'][0]['status']],
        'Le rapprochement de delisting reste bloqué pour : ' . $case);
}

$boundaryEntries = array_map(static function (stdClass $entry): stdClass { return clone $entry; }, array_slice($delistingEntries, 0, 2));
$boundaryEntries[1]->time = $boundaryEntries[0]->time + 86400;
$boundaryEntries[1]->amount = $boundaryEntries[1]->balance = '0.0005049';
$boundaryReport = TaxReport::summarize(array_reverse(array_merge($delistingBase, $boundaryEntries)),
    $delistingDate, true, $delistingQuote);
expect(1, count($boundaryReport['delistingConversions']), 'Les limites de 24 h et 1 % sont inclusives');

$duringConversion = [
    movement('2025-03-31T19:00:00+02:00', 'SALE', 'trade', 'USDT', '-0.0000015', '0'),
    movement('2025-03-31T19:00:00+02:00', 'SALE', 'trade', 'ZEUR', '400', '400'),
];
$report = TaxReport::summarize(array_reverse(array_merge($delistingBase, array_slice($delistingEntries, 0, 2), $duringConversion)),
    $delistingDate, true, $delistingQuote);
expect(['incomplete', null, 1], [$report['years'][0]['status'], $report['years'][0]['sales'][0]['gain'],
    count($report['delistingConversions'])], 'Une vente entre les deux écritures ne produit pas un résultat fiscal sur une valorisation partielle');
expect(true, strpos($report['problemTransactions'][0]['reason'], 'Cession pendant une conversion') !== false,
    'La vente pendant une conversion est explicitement signalée');

$yearBoundaryEntries = array_map(static function (stdClass $entry): stdClass { return clone $entry; }, array_slice($delistingEntries, 0, 2));
$yearBoundaryEntries[0]->time = strtotime('2025-12-31T23:00:00+01:00');
$yearBoundaryEntries[1]->time = strtotime('2026-01-01T01:00:00+01:00');
$report = TaxReport::summarize(array_reverse(array_merge($delistingBase, $yearBoundaryEntries)),
    new DateTimeImmutable('2026-01-02'), true, $delistingQuote);
expect([null, 'Conversion de delisting en cours à la date de valorisation', true],
    [$report['years'][1]['value'], $report['years'][1]['valueReason'], $report['years'][0]['value'] !== null],
    'Une conversion traversant le 31 décembre masque seulement la valorisation pendant le transit');
$historicalConversions = array_map(static function (stdClass $entry): stdClass { return clone $entry; }, array_slice($delistingEntries, 0, 2));
foreach ($historicalConversions as $entry) {
    $entry->time -= 7 * 365 * 86400;
}
$report = TaxReport::summarize(array_reverse($historicalConversions), $delistingDate, true, $delistingQuote);
expect([[], 'incomplete'], [$report['delistingConversions'], $report['years'][0]['status']],
    'La reconnaissance de delisting ne masque pas un historique antérieur à 2019');

$stakeDebit = movement('2026-01-10T10:00:00Z', 'PRIVATE-DEBIT', 'transfer', 'XXBT', '-0.1250', '0.875');
$stakeCredit = movement('2026-01-10T10:00:00Z', 'PRIVATE-CREDIT', 'transfer', 'XXBT.F', '0.125', '0.125');
$stakeDebit->time += 0.5;
$stakeCredit->time += 0.5;
$stakeHistory = [
    movement('2026-01-01T10:00:00Z', 'D', 'deposit', 'ZEUR', '400', '400'),
    movement('2026-01-01T10:01:00Z', 'B', 'trade', 'ZEUR', '-400', '0'),
    movement('2026-01-01T10:01:00Z', 'B', 'trade', 'XXBT', '1', '1'),
];
$sameTimeSale = [
    movement('2026-01-10T10:00:00Z', 'S', 'trade', 'XXBT', '-0.5', '0.375'),
    movement('2026-01-10T10:00:00Z', 'S', 'trade', 'ZEUR', '500', '500'),
];
foreach ($sameTimeSale as $entry) {
    $entry->time += 0.5;
}
$stakeReport = TaxReport::summarize(array_reverse(array_merge($stakeHistory, [$stakeDebit], $sameTimeSale, [$stakeCredit])),
    $date, true, static function (string $asset): ?float { return $asset === 'XXBT' ? 1000.0 : null; });
expect(['profit', 1000.0, 300.0, []], [$stakeReport['years'][0]['status'], $stakeReport['years'][0]['sales'][0]['portfolio'],
    $stakeReport['years'][0]['gain'], $stakeReport['problemTransactions']],
    'Le transfert sans refid commun est neutre même lorsqu’une cession intervient au même instant');
expect([
    ['date' => '10/01/2026 11:00:00', 'year' => 2026, 'asset' => 'XXBT', 'amount' => '0.125',
        'debitAsset' => 'XXBT', 'creditAsset' => 'XXBT.F'],
], $stakeReport['stakingTransfers'], 'Deux transferts de type transfer sans sous-type sont appariés par instant et crypto équivalente');

$ambiguousCredit = clone $stakeCredit;
$ambiguousCredit->refid = 'PRIVATE-AMBIGUOUS';
$ambiguousCredit->balance = '0.25';
$withFeeDebit = movement('2026-01-12T10:00:00Z', 'PRIVATE-FEE', 'transfer', 'XXBT', '-0.25', '0.624', '0.001');
$withoutFeeCredit = movement('2026-01-12T10:00:00Z', 'PRIVATE-NOFEE', 'transfer', 'XXBT.F', '0.25', '0.5');
$transferLogs = [];
$ambiguousReport = TaxReport::summarize(array_reverse(array_merge($stakeHistory, [
    $stakeDebit, $stakeCredit, $ambiguousCredit, $withFeeDebit, $withoutFeeCredit,
])), $date, true, $price, static function (string $message) use (&$transferLogs): void { $transferLogs[] = $message; });
expect([[], 'incomplete', 5, 5], [$ambiguousReport['stakingTransfers'], $ambiguousReport['years'][0]['status'],
    count($ambiguousReport['problemTransactions']), count($transferLogs)],
    'Une correspondance ambiguë ou avec frais reste bloquante, avec un diagnostic pour chaque ligne même après le premier blocage');
expect(true, strpos($transferLogs[0], '10/01/2026 10:00:00.5 UTC') !== false
    && strpos($transferLogs[0], 'plusieurs écritures candidates') !== false
    && strpos($transferLogs[3], 'frais non nuls') !== false
    && !preg_match('/PRIVATE-|0\\.125|0\\.001/', implode("\n", $transferLogs)),
    'Les diagnostics indiquent l’instant et le motif sans publier les références ni les montants');

foreach ([
    ['ATOM.S', 'ATOM', '4.774047', '0.225953', '2024-02-22T14:18:44Z'],
    ['DOT28.S', 'DOT', '1.43279095', '3.56720905', '2024-03-05T14:19:14Z'],
] as [$code, $asset, $amount, $intermediate, $instant]) {
    $opening = [
        movement('2024-01-01T11:00:00Z', 'DEPOSIT', 'deposit', 'ZEUR', '100', '100'),
        movement('2024-01-01T12:00:00Z', 'BUY', 'trade', 'ZEUR', '-100', '0'),
        movement('2024-01-01T12:00:00Z', 'BUY', 'trade', $code, '5', '5'),
    ];
    $debit = movement($instant, 'MIGRATION-OUT', 'transfer', $code, '-' . $amount, $intermediate);
    $credit = movement($instant, 'MIGRATION-IN', 'transfer', $code, $amount, '5');
    $debit->subtype = $credit->subtype = 'migration';
    $priceMigration = static function (): float { return 20.0; };
    $migrated = TaxReport::summarize(array_reverse(array_merge($opening, [$credit, $debit])), $date, true, $priceMigration);
    $transfer = $migrated['stakingTransfers'][0] ?? [];
    expect([1, $code, $code, $amount, [], 'noSales', [$asset => 5.0], 100.0], [
        count($migrated['stakingTransfers']), $transfer['debitAsset'] ?? null, $transfer['creditAsset'] ?? null, $transfer['amount'] ?? null,
        $migrated['problemTransactions'], $migrated['years'][0]['status'], $migrated['years'][0]['composition'], $migrated['years'][0]['basis'],
    ], 'Une migration du même actif est neutre même avec les jambes livrées dans l’ordre inverse');

    $credit->time += 0.000006;
    $microsecondMigration = TaxReport::summarize(array_reverse(array_merge($opening, [$credit, $debit])), $date, true, $priceMigration);
    expect([1, [], [$asset => 5.0]], [count($microsecondMigration['stakingTransfers']),
        $microsecondMigration['problemTransactions'], $microsecondMigration['years'][0]['composition']],
        'Un écart de six microsecondes entre deux jambes de migration reste neutre');
    $extraCredit = clone $credit;
    $extraCredit->refid = 'OTHER-MIGRATION';
    $ambiguousMigration = TaxReport::summarize(array_reverse(array_merge($opening, [$credit, $debit, $extraCredit])),
        $date, true, $priceMigration);
    expect([], $ambiguousMigration['stakingTransfers'], 'Une tolérance temporelle ne permet pas de choisir arbitrairement entre deux contreparties');
    $credit->time += 0.125;
    $notMatched = TaxReport::summarize(array_reverse(array_merge($opening, [$debit, $credit])), $date, true, $priceMigration);
    expect([[], 2], [$notMatched['stakingTransfers'], count($notMatched['problemTransactions'])],
        'Les fractions de seconde doivent aussi correspondre pour une migration du même actif');
}

$marginCashFlows = [
    movement('2018-04-27T15:51:28Z', 'OPEN', 'margin', 'ZEUR', '0', '0.974', '0.026'),
    movement('2018-04-27T19:51:55Z', 'R1', 'rollover', 'ZEUR', '0', '0.9725', '0.0015'),
    movement('2018-04-27T23:52:18Z', 'R2', 'rollover', 'ZEUR', '0', '0.971', '0.0015'),
    movement('2018-04-28T03:52:24Z', 'R3', 'rollover', 'ZEUR', '0', '0.9695', '0.0015'),
    movement('2018-04-28T07:52:50Z', 'R4', 'rollover', 'ZEUR', '0', '0.968', '0.0015'),
    movement('2018-04-28T08:45:44Z', 'CLOSE', 'margin', 'ZEUR', '0.1068', '1.0348', '0.04'),
];
$cashReport = TaxReport::summarize(array_reverse(array_merge([
    movement('2018-04-27T15:00:00Z', 'FUND', 'deposit', 'ZEUR', '1', '1'),
], $marginCashFlows)), $date, true, $price, null, [], [], true, true);
expect([6, 0.1068, 0.066, 0.006, 0.0348], [
    $cashReport['marginSummary'][0]['count'], $cashReport['marginSummary'][0]['gross'],
    round($cashReport['marginSummary'][0]['fees'], 4), $cashReport['marginSummary'][0]['rollover'],
    round($cashReport['marginSummary'][0]['net'], 4),
], 'Le résultat marge séparé inclut les frais d’ouverture, de clôture et de rollover sans inventer d’exécution Spot');
expect([[], [], 'incomplete', 0.0], [$cashReport['problemTransactions'], $cashReport['years'][0]['sales'],
    $cashReport['years'][0]['status'], $cashReport['years'][0]['value']],
    'La marge reconnue ne produit plus un rejet global mais son traitement fiscal reste à vérifier');
$invalidRollover = movement('2022-01-01T10:00:00Z', 'INVALID-ROLLOVER', 'rollover', 'ZEUR', '1', '1', '0');
$invalidRolloverReport = TaxReport::summarize([$invalidRollover], $date, true, $price, null, [], [], true, true);
expect([[], 1], [$invalidRolloverReport['marginSummary'], count($invalidRolloverReport['problemTransactions'])],
    'Un rollover dont le montant hors frais est non nul ne doit pas être accepté comme simple financement');

$unknownCredit = movement('2022-02-19T02:19:22Z', 'PRIVATE-REFERENCE', 'transfer', 'SGB', '2.123456789', '2.123456789');
$creditDiagnostics = [];
$unknownReport = TaxReport::summarize([$unknownCredit], $date, true, static function (): float { return 1.0; },
    static function (string $message) use (&$creditDiagnostics): void { $creditDiagnostics[] = $message; }, [], [], true, true);
expect([[], ['SGB' => 2.123456789], 2.123456789, 'incomplete'], [$unknownReport['airdrops'],
    $unknownReport['years'][0]['composition'], $unknownReport['years'][0]['value'], $unknownReport['years'][0]['status']],
    'Un crédit isolé entre dans les soldes sans être assimilé à un airdrop ni acquérir un coût fiscal supposé');
expect(true, strpos($creditDiagnostics[1], 'amount=2.123456789 ; fee=0 ; balance=2.123456789') !== false
    && strpos($creditDiagnostics[1], 'PRIVATE-REFERENCE') === false, 'Le détail du transfert fournit des montants exacts et une référence anonymisée');

$airdropOne = movement('2024-04-08T13:25:00Z', 'FLR-A', 'staking', 'FLR.S', '1.0997', '1.0997');
$airdropOne->subtype = 'airdrop';
$airdropTwo = movement('2024-04-22T13:25:00Z', 'FLR-B', 'staking', 'FLR.S', '1.0505', '2.1502');
$airdropTwo->subtype = 'airdrop';
$airdropReport = TaxReport::summarize(array_reverse([
    $airdropOne,
    $airdropTwo,
    movement('2026-01-15T11:00:00Z', 'SELL-FLR', 'trade', 'FLR.S', '-1', '1.1502'),
    movement('2026-01-15T11:00:00Z', 'SELL-FLR', 'trade', 'ZEUR', '100', '100'),
]), $date, true, static function (): float { return 100.0; }, null, [], [], true);
expect([['year' => 2024, 'provisional' => false, 'asset' => 'FLR', 'count' => 2, 'amount' => '2.1502']],
    $airdropReport['airdrops'], 'Les crédits FLR.S reconnus sont regroupés séparément sous FLR');
[$airdropYear] = $airdropReport['years'];
expect([[], [], ['FLR' => 1.1502], 115.02, 215.02, 'incomplete', null], [
    $airdropReport['stakingRewards'], $airdropReport['problemTransactions'], $airdropYear['composition'],
    round($airdropYear['value'], 2), round($airdropYear['sales'][0]['walletValue'], 2), $airdropYear['status'], $airdropYear['gain'],
], 'L’airdrop modifie les soldes et la valorisation sans supposer un coût fiscal nul ni bloquer le suivi du portefeuille');
expect('Airdrop : capital fiscal à vérifier (FLR, 08/04/2024)', $airdropYear['reason'], 'Le motif de vérification est explicite');

$earnAtom = movement('2022-01-02T10:00:00Z', 'EARN', 'earn', 'ATOM', '0.000000000000000001', '0.000000000000000001');
$earnAtom->subtype = 'reward';
$earnAllocation = movement('2022-01-02T09:00:00Z', 'ALLOC', 'earn', 'ATOM.B', '1', '1');
$earnAllocation->subtype = 'allocation';
$usdReward = movement('2022-01-02T11:00:00Z', 'USD', 'earn', 'USD.F', '0.1', '0.1');
$usdReward->subtype = 'reward';
$stakingReport = TaxReport::summarize(array_reverse([
    movement('2021-12-31T22:59:59Z', 'OLD', 'staking', 'ATOM.S', '0.005', '0.005'),
    movement('2021-12-31T23:00:00Z', 'NEW', 'staking', 'ATOM.S', '0.99', '0.994', '0.001'),
    movement('2022-01-01T10:00:00Z', 'CARRY', 'staking', 'ATOM.S', '0.01', '1.004'),
    $earnAllocation,
    $earnAtom,
    $usdReward,
    movement('2022-01-03T10:00:00Z', 'BALANCE', 'staking', 'DOT28.S', '0.1', '0.2'),
    movement('2026-03-03T10:00:00Z', 'FUTURE', 'staking', 'ATOM.S', '1', '2.004'),
]), $date, true, $price);
expect([
    ['year' => 2022, 'provisional' => false, 'asset' => 'ATOM', 'count' => 3, 'amount' => '1.000000000000000001'],
    ['year' => 2022, 'provisional' => false, 'asset' => 'DOT', 'count' => 1, 'amount' => '0.1'],
    ['year' => 2021, 'provisional' => false, 'asset' => 'ATOM', 'count' => 1, 'amount' => '0.005'],
], $stakingReport['stakingRewards'], 'Le total hors frais agrège les crédits anciens et Earn par année de Paris et par crypto, sans fiat ni opération après la date du bilan');
expect(['incomplete', 'Récompense de staking ou Earn : traitement fiscal non pris en charge (31/12/2021)'],
    [$stakingReport['years'][0]['status'], $stakingReport['years'][0]['reason']],
    'Le premier crédit de récompense bloque toujours le calcul fiscal avec un motif explicite');
expect(['DOT28.S' => 'Solde du registre non réconcilié (DOT28.S)', 'USD.F' => 'type d’opération hors périmètre',
    'ATOM.B' => 'type d’opération hors périmètre'],
    array_column($stakingReport['problemTransactions'], 'reason', 'asset'),
    'Le relevé ne masque ni une incohérence de solde, ni une récompense fiat, ni une allocation Earn');

$oldMovements = [
    movement('2016-04-25T10:00:00Z', 'D', 'deposit', 'ZEUR', '400', '400'),
    movement('2017-05-01T10:00:00Z', 'W', 'withdrawal', 'ZEUR', '-25', '375'),
    movement('2018-04-26T10:00:00Z', 'A', 'trade', 'ZEUR', '-250', '120', '5'),
    movement('2018-04-26T10:00:00Z', 'A', 'trade', 'XXBT', '1', '1'),
];
$openingReportDate = new DateTimeImmutable('2019-06-01T12:00:00Z');
$sale2019 = [
    movement('2018-12-31T23:00:00Z', 'S', 'trade', 'XXBT', '-1', '0'),
    movement('2018-12-31T23:00:00Z', 'S', 'trade', 'ZEUR', '500', '620'),
];
$result = TaxReport::summarize(array_reverse(array_merge($oldMovements, $sale2019)), $openingReportDate, true, $price)['years'];
$oldSpotMovements = array_map(static function (stdClass $entry): stdClass {
    $entry = clone $entry;
    if ($entry->type === 'trade') {
        $entry->subtype = 'tradespot';
    }
    return $entry;
}, $oldMovements);
expect($result, TaxReport::summarize(array_reverse(array_merge($oldSpotMovements, $sale2019)), $openingReportDate, true, $price)['years'],
    'Les achats tradespot antérieurs à 2019 alimentent le capital sans avertissement injustifié');
expect([2019, 2018, 2017, 2016], array_column($result, 'year'), 'Les écritures anciennes gardent leur année réelle');
[$fiscal, $historic, $withdrawal, $deposit] = $result;
expect([400.0, 25.0, 255.0, 'historical', null, null],
    [$deposit['deposits'], $withdrawal['withdrawals'], $historic['purchases'], $historic['status'], $historic['basis'], $historic['gain']],
    'L’historique avant 2019 présente les mouvements, sans résultat fiscal');
expect(['01/01/2019 00:00:00', 'profit', 255.0, 245.0],
    [$fiscal['sales'][0]['date'], $fiscal['status'], $fiscal['recovered'], $fiscal['gain']],
    'Le coût des actifs acquis avant 2019 et conservés alimente une cession sous le nouveau régime');

$sale2018 = array_map(static function (stdClass $entry): stdClass {
    $entry = clone $entry;
    $entry->time--;
    return $entry;
}, $sale2019);
[$fiscal, $historic] = TaxReport::summarize(array_reverse(array_merge($oldMovements, $sale2018)), $openingReportDate, true, $price)['years'];
expect([500.0, [], null, 'noSales', 0.0], [$historic['proceeds'], $historic['sales'], $historic['gain'], $fiscal['status'], $fiscal['basis']],
    'Une vente intégrale avant 2019 retire le coût de l’actif du capital de départ, sans appliquer le 2086 à la vente');

$oldStakeReport = TaxReport::summarize(array_reverse(array_merge($oldMovements, [
    movement('2018-05-01T10:00:00Z', 'OUT', 'transfer', 'XXBT', '-0.125', '0.875'),
    movement('2018-05-01T10:00:00Z', 'IN', 'transfer', 'XXBT.F', '0.125', '0.125'),
    movement('2018-06-01T10:00:00Z', 'SALE', 'trade', 'XXBT', '-0.875', '0'),
    movement('2018-06-01T10:00:00Z', 'SALE', 'trade', 'ZEUR', '400', '520'),
])), $openingReportDate, true, $price);
expect(['noSales', 31.875, null], [$oldStakeReport['years'][0]['status'], $oldStakeReport['years'][0]['basis'],
    $oldStakeReport['openingBasisReason']],
    'Vendre tout le solde Spot avant 2019 conserve le coût des unités transférées et encore détenues en staking');

$partialSale = [
    movement('2018-07-01T10:00:00Z', 'P', 'trade', 'XXBT', '-0.25', '0.74', '0.01'),
    movement('2018-07-01T10:00:00Z', 'P', 'trade', 'ZEUR', '150', '270'),
];
$report = TaxReport::summarize(array_reverse(array_merge($oldMovements, $partialSale)), $openingReportDate, true, $price);
expect([188.7, null], [$report['years'][0]['basis'], $report['openingBasisReason']],
    'Une vente partielle avec coût unitaire connu retire le coût des unités sorties, frais en crypto compris');
$report = TaxReport::summarize(array_reverse(array_merge($oldMovements, $partialSale, [
    movement('2019-01-02T10:00:00Z', 'S', 'trade', 'XXBT', '-0.37', '0.37'),
    movement('2019-01-02T10:00:00Z', 'S', 'trade', 'ZEUR', '250', '520'),
])), $openingReportDate, true, $price);
expect(['exempt', 188.7, 94.35, 155.65], [$report['years'][0]['status'], $report['years'][0]['sales'][0]['basis'],
    round($report['years'][0]['recovered'], 2), round($report['years'][0]['gain'], 2)],
    'La première vente de 2019 utilise le capital reconstitué, pas le coût initial avant la vente de 2018');

$secondPurchase = [
    movement('2018-08-01T10:00:00Z', 'Q', 'trade', 'ZEUR', '-100', '170'),
    movement('2018-08-01T10:00:00Z', 'Q', 'trade', 'XXBT', '0.5', '1.24'),
];
$mixedCosts = array_merge($oldMovements, $partialSale, $secondPurchase);
$report = TaxReport::summarize(array_reverse(array_merge($mixedCosts, [
    movement('2018-09-01T10:00:00Z', 'R', 'trade', 'XXBT', '-0.24', '1'),
    movement('2018-09-01T10:00:00Z', 'R', 'trade', 'ZEUR', '70', '240'),
])), $openingReportDate, true, $price);
expect(['incomplete', null, 'Vente partielle avant 2019 : coût des unités restantes indéterminé (XXBT)'],
    [$report['years'][0]['status'], $report['years'][0]['basis'], $report['openingBasisReason']],
    'Une vente partielle à partir d’achats de coûts différents ne suppose pas une affectation des unités');
expect(['01/09/2018 12:00:00', 'XXBT / ZEUR'], [
    $report['problemTransactions'][0]['date'], $report['problemTransactions'][0]['asset'],
], 'La vente partielle qui empêche de reconstituer le capital de départ est identifiée dans le tableau');
$report = TaxReport::summarize(array_reverse(array_merge($mixedCosts, [
    movement('2018-09-01T10:00:00Z', 'R', 'trade', 'XXBT', '-1.24', '0'),
    movement('2018-09-01T10:00:00Z', 'R', 'trade', 'ZEUR', '400', '570'),
])), $openingReportDate, true, $price);
expect([0.0, null], [$report['years'][0]['basis'], $report['openingBasisReason']],
    'Une liquidation intégrale ne laisse aucun coût ambigu à reporter');
expect([], $report['problemTransactions'], 'Une liquidation intégrale qui résout le coût restant ne conserve pas de faux blocage dans la liste');

$oldExchange = [
    movement('2018-08-03T10:00:00Z', 'E', 'trade', 'XXBT', '-1', '0'),
    movement('2018-08-03T10:00:00Z', 'E', 'trade', 'XETH', '2', '2'),
];
[$fiscal, $historic] = TaxReport::summarize(array_reverse(array_merge($oldMovements, $oldExchange)), $openingReportDate, true, $price)['years'];
expect(['incomplete', null, true, 900.0], [$fiscal['status'], $fiscal['basis'],
    strpos($fiscal['reason'] ?? '', 'échange crypto-crypto antérieur') !== false, $historic['value']],
    'Un échange ancien bloque le capital fiscal mais pas la valorisation indicative des soldes réconciliés');

$unsupportedTrade = array_reverse([
    movement('2018-04-25T10:00:00Z', 'D', 'deposit', 'ZUSD', '400', '400'),
    movement('2018-04-26T10:00:00Z', 'T', 'trade', 'ZUSD', '-250', '150'),
    movement('2018-04-26T10:00:00Z', 'T', 'trade', 'XXBT', '1', '1'),
]);
$quote = static function (string $asset, float $time): ?float {
    expect('XXBT', $asset, 'Le solde en dollars ne fait pas partie de la valeur crypto');
    return $time < strtotime('2019-01-01T00:00:00Z') ? 500.0 : 650.0;
};
[$fiscal, $historic] = TaxReport::summarize($unsupportedTrade, $openingReportDate, true, $quote)['years'];
expect(['incomplete', null, 650.0, 500.0], [$fiscal['status'], $fiscal['basis'], $fiscal['value'], $historic['value']],
    'Un trade ancien non reconnu fiscalement ne masque pas les valeurs crypto si les soldes sont réconciliés');

$margin = movement('2018-04-26T23:44:31Z', 'REFERENCE-PRIVEE', 'trade', 'ZEUR', '-11.12', '108.75', '0.13');
$margin->subtype = 'margin';
$diagnostics = [];
[$fiscal, $historic] = TaxReport::summarize(array_reverse(array_merge($oldMovements, [
    $margin,
    movement('2018-04-26T23:44:31Z', 'REFERENCE-PRIVEE', 'trade', 'XXBT', '0.25', '1.25'),
    movement('2018-04-27T12:00:00Z', 'B', 'transfer', 'ZEUR', '1', '109.75'),
])), $openingReportDate, true, $price, static function (string $message) use (&$diagnostics): void {
    $diagnostics[] = $message;
})['years'];
$noMarginHistory = 'Rapprochement des opérations sur marge impossible : aucune transaction retournée par Kraken pour rapprocher les écritures de marge';
expect(['incomplete', $noMarginHistory, 1250.0],
    [$fiscal['status'], $historic['reason'], $historic['value']],
    'Le motif précis de marge est affiché sans changer le blocage ni la valorisation');
expect([
    'Bilan fiscal : ' . $noMarginHistory . '.',
    'Bilan fiscal : opération non prise en charge le 26/04/2018 23:44:31 UTC — ' . $noMarginHistory . ' (2 écriture(s)) : '
    . 'type="trade", subtype="margin", aclass="currency", asset="ZEUR", signe du montant=-, signe des frais=+ ; '
    . 'type="trade", subtype="", aclass="currency", asset="XXBT", signe du montant=+, signe des frais=0.',
    'Bilan fiscal : opération non prise en charge le 27/04/2018 12:00:00 UTC — '
    . 'Transfert non rapproché : actif non crypto ou classe non prise en charge (1 écriture(s)) : '
    . 'type="transfer", subtype="", aclass="currency", asset="ZEUR", signe du montant=+, signe des frais=0.',
], $diagnostics, 'Le premier blocage et les transferts non rapprochés sont détaillés sans montants, soldes ni référence');
$problems = TaxReport::summarize(array_reverse(array_merge($oldMovements, [
    $margin,
    movement('2018-04-26T23:44:31Z', 'REFERENCE-PRIVEE', 'trade', 'XXBT', '0.25', '1.25'),
    movement('2018-04-27T12:00:00Z', 'B', 'transfer', 'ZEUR', '1', '109.75'),
])), $openingReportDate, true, $price)['problemTransactions'];
expect([
    ['date' => '27/04/2018 14:00:00', 'source' => 'Ledgers', 'type' => 'transfer', 'asset' => 'ZEUR',
        'reason' => 'Transfert non rapproché : actif non crypto ou classe non prise en charge',
        'movements' => [['asset' => 'ZEUR', 'amount' => '1', 'fee' => '0']]],
    ['date' => '27/04/2018 01:44:31', 'source' => 'Ledgers', 'type' => 'trade', 'asset' => 'ZEUR / XXBT',
        'reason' => $noMarginHistory, 'movements' => [
            ['asset' => 'ZEUR', 'amount' => '-11.12', 'fee' => '0.13'],
            ['asset' => 'XXBT', 'amount' => '0.25', 'fee' => '0'],
        ], 'details' => 'Sous-type Kraken : margin'],
], $problems, 'Tous les groupes non pris en charge sont listés après le premier blocage, une seule fois et du plus récent au plus ancien');

$missingValue = TaxReport::summarize($unsupportedTrade, $openingReportDate, true, static function (): ?float { return null; })['years'][0];
expect([null, null, ['XXBT']], [$missingValue['value'], $missingValue['partialValue'], $missingValue['missingRates']],
    'Un cours manquant ne produit pas une valorisation partielle ou nulle');
$mixedRates = TaxReport::summarize(array_merge([
    movement('2018-05-01T10:00:00Z', 'U', 'deposit', 'XYZ', '1', '1'),
    movement('2018-04-30T10:00:00Z', 'V', 'deposit', 'ABC', '2', '2'),
], $unsupportedTrade), $openingReportDate, true, static function (string $asset, float $time, bool $indicative): ?float {
    return $indicative && $asset === 'XXBT' ? 650.0 : null;
})['years'][0];
expect([null, 650.0, ['ABC', 'XYZ'], null], [$mixedRates['value'], $mixedRates['partialValue'], $mixedRates['missingRates'], $mixedRates['basis']],
    'Le sous-total est distinct du total et liste tous les actifs sans cours, sans débloquer le capital fiscal');
$unsupportedTrade[0]->balance = '2';
$unreconciled = TaxReport::summarize($unsupportedTrade, $openingReportDate, true, $quote)['years'][0];
expect([null, true], [$unreconciled['value'], strpos($unreconciled['valueReason'] ?? '', 'Soldes du registre non réconciliés') === 0],
    'Une divergence de solde ne doit pas produire de valorisation');

$marginOpenTime = (new DateTimeImmutable('2018-04-27T10:00:00Z'))->getTimestamp();
$marginOpenLedger = movement('2018-04-27T10:00:00Z', 'M-OPEN', 'margin', 'ZEUR', '0', '119.9', '0.1');
$marginOpen = (object) [
    'time' => (string) $marginOpenTime, 'type' => 'buy', 'pair' => 'XXBTZEUR',
    'vol' => '0.5', 'cost' => '50', 'fee' => '0.05', 'margin' => '20',
    'ledgers' => ['M-OPEN'],
];
$marginPairAssets = ['XXBTZEUR' => ['base' => 'XXBT', 'quote' => 'ZEUR']];
$marginLedger = array_merge(array_reverse($oldMovements), ['M-OPEN' => $marginOpenLedger]);
$marginReport = TaxReport::summarize($marginLedger, $openingReportDate, true, $price, null,
    ['OPEN' => $marginOpen], $marginPairAssets);
expect([true, null, 305.05, 1500.0], [
    $marginReport['marginReconciled'], $marginReport['openingBasisReason'],
    $marginReport['years'][0]['basis'], $marginReport['years'][1]['value'],
], 'Un achat long sur marge apparié ajoute le coût Spot au capital 2019 et à la valeur du portefeuille');
expect([], $marginReport['problemTransactions'], 'Une marge correctement rapprochée ne génère pas de transaction problématique');

$marginCloseLedger = movement('2019-01-02T10:00:00Z', 'M-CLOSE', 'margin', 'ZEUR', '40', '159.89', '0.01');
$marginClose = (object) [
    'time' => (string) (new DateTimeImmutable('2019-01-02T10:00:00Z'))->getTimestamp(),
    'type' => 'sell', 'pair' => 'XXBTZEUR', 'vol' => '0.25', 'cost' => '90',
    'fee' => '0.09', 'margin' => '10', 'postxid' => 'OPEN', 'ledgers' => ['M-CLOSE'],
];
$marginReport = TaxReport::summarize(
    array_merge(array_reverse($oldMovements), [
        'M-OPEN' => $marginOpenLedger, 'M-CLOSE' => $marginCloseLedger,
    ]),
    $openingReportDate,
    true,
    $price,
    null,
    ['OPEN' => $marginOpen, 'CLOSE' => $marginClose],
    $marginPairAssets
);
expect([true, 'exempt', 89.91, 0.09, 305.05, 50.84166666666667], [
    $marginReport['marginReconciled'], $marginReport['years'][0]['status'],
    $marginReport['years'][0]['proceeds'], $marginReport['years'][0]['fees'],
    $marginReport['years'][0]['sales'][0]['basis'], $marginReport['years'][0]['sales'][0]['recovered'],
], 'Une clôture longue en EUR utilise le prix brut d’exécution et non le P/L net du registre');
expect(1250.0, $marginReport['years'][0]['value'],
    'La quantité restante d’une position longue partiellement clôturée reste dans le portefeuille valorisé');

$shortMarginTrade = clone $marginOpen;
$shortMarginTrade->type = 'sell';
$shortReport = TaxReport::summarize(
    array_merge(array_reverse($oldMovements), ['M-OPEN' => $marginOpenLedger]),
    $openingReportDate,
    true,
    $price,
    null,
    ['SHORT' => $shortMarginTrade],
    $marginPairAssets
);
expect([false, 'incomplete'], [$shortReport['marginReconciled'], $shortReport['years'][0]['status']],
    'Une position courte sur marge non rapprochée reste bloquante');

$missingLinkTrade = clone $marginOpen;
$missingLinkTrade->ledgers = ['MISSING-LEDGER'];
$missingLinkReport = TaxReport::summarize(
    array_merge(array_reverse($oldMovements), ['M-OPEN' => $marginOpenLedger]),
    $openingReportDate,
    true,
    $price,
    null,
    ['OPEN' => $missingLinkTrade],
    $marginPairAssets
);
expect([false, 'incomplete'], [$missingLinkReport['marginReconciled'], $missingLinkReport['years'][0]['status']],
    'Une exécution sans lien complet vers les écritures reste bloquante');

$nonEuroMarginReport = TaxReport::summarize(
    array_merge(array_reverse($oldMovements), ['M-OPEN' => $marginOpenLedger]),
    $openingReportDate,
    true,
    $price,
    null,
    ['OPEN' => $marginOpen],
    ['XXBTZEUR' => ['base' => 'XXBT', 'quote' => 'ZUSD']]
);
expect([false, 'incomplete'], [$nonEuroMarginReport['marginReconciled'], $nonEuroMarginReport['years'][0]['status']],
    'Une paire de marge hors EUR ne reçoit pas une conversion implicite');
expect(true, strpos($nonEuroMarginReport['openingBasisReason'], 'paire de position non cotée en EUR') !== false,
    'Le motif distingue une paire non EUR d’une paire inconnue');

$unknownPairTrade = clone $marginOpen;
$unknownPairTrade->pair = 'DELISTEDPAIR';
unset($unknownPairTrade->cost);
$unknownPairReport = TaxReport::summarize($marginLedger, $openingReportDate, true, $price, null,
    ['OPEN' => $unknownPairTrade], $marginPairAssets);
expect([
    ['asset' => 'actif de base', 'amount' => '0.5', 'fee' => null],
    ['asset' => 'devise de cotation', 'amount' => null, 'fee' => '0.05'],
], $unknownPairReport['problemTransactions'][0]['movements'], 'Une paire inconnue ne donne ni unités inventées ni montant nul pour une valeur manquante');

$noLedgerLinks = clone $marginOpen;
unset($noLedgerLinks->ledgers);
$noLedgerLinks->ordertxid = 'PRIVATE-ORDER-ID';
$diagnostics = [];
$noLinksReport = TaxReport::summarize($marginLedger, $openingReportDate, true, $price,
    static function (string $message) use (&$diagnostics): void { $diagnostics[] = $message; },
    ['PRIVATE-TRADE-ID' => $noLedgerLinks], $marginPairAssets);
expect([false, 'incomplete', 2], [
    $noLinksReport['marginReconciled'], $noLinksReport['years'][0]['status'], count($noLinksReport['problemTransactions']),
], 'Des liens ledgers absents restent bloquants et sont visibles pour l’exécution et pour le registre');
expect(true, strpos($noLinksReport['openingBasisReason'], 'liens ledgers absents') !== false,
    'Le défaut des liens retournés par Kraken apparaît dans le résultat');
expect(true, strpos($diagnostics[1], 'margin=positif, posstatus=absent, postxid=absent, closing=absent, ledgers=NULL') !== false,
    'Le diagnostic détaille les caractéristiques du rejet sans données privées');
expect(false, strpos(implode("\n", $diagnostics), 'PRIVATE-') !== false
    || strpos(implode("\n", $diagnostics), 'M-OPEN') !== false
    || strpos(implode("\n", $diagnostics), '119.9') !== false
    || strpos(implode("\n", $diagnostics), '0.05') !== false,
    'Les identifiants, montants et soldes ne sont pas journalisés');
expect(['27/04/2018 12:00:00', 'TradesHistory', 'buy', 'XXBTZEUR'], [
    $noLinksReport['problemTransactions'][0]['date'], $noLinksReport['problemTransactions'][0]['source'],
    $noLinksReport['problemTransactions'][0]['type'], $noLinksReport['problemTransactions'][0]['asset'],
], 'L’exécution rejetée apparaît dans le tableau avec sa date en heure de Paris');
expect([
    ['asset' => 'XXBT', 'amount' => '0.5', 'fee' => null],
    ['asset' => 'ZEUR', 'amount' => '50', 'fee' => '0.05'],
], $noLinksReport['problemTransactions'][0]['movements'], 'L’exécution rejetée indique le volume et le montant brut, avec les frais dans la devise de cotation');
expect(true, strpos($noLinksReport['problemTransactions'][0]['details'] ?? '', 'ledgers=NULL') !== false,
    'Le tableau affiche les indices sûrs expliquant le rejet de TradesHistory');
$marginLedgerProblem = array_values(array_filter($noLinksReport['problemTransactions'], static function (array $problem): bool {
    return $problem['source'] === 'Ledgers' && $problem['type'] === 'margin';
}))[0] ?? null;
expect(true, is_array($marginLedgerProblem)
    && strpos($marginLedgerProblem['reason'], 'Rapprochement global non validé') !== false,
    'Les écritures margin indiquent un échec global sans leur attribuer le motif détaillé du trade');

$unlinkedClose = clone $marginOpen;
$unlinkedClose->margin = '0';
$unlinkedClose->misc = 'closing';
$closeReport = TaxReport::summarize($marginLedger, $openingReportDate, true, $price, null,
    ['CLOSE' => $unlinkedClose], $marginPairAssets);
expect([false, 'incomplete', true], [
    $closeReport['marginReconciled'], $closeReport['years'][0]['status'],
    strpos($closeReport['openingBasisReason'], 'clôture sans lien postxid') !== false,
], 'Une clôture marquée closing, même de marge initiale nulle, ne peut pas être ignorée ni transformée en ouverture');

$shortClose = clone $marginOpen;
$shortClose->postxid = 'PRIVATE-OPEN-ID';
$shortClose->misc = 'closing';
$shortCloseReport = TaxReport::summarize($marginLedger, $openingReportDate, true, $price, null,
    ['SHORT-CLOSE' => $shortClose], $marginPairAssets);
expect(true, strpos($shortCloseReport['openingBasisReason'], 'clôture d’une position courte') !== false,
    'Un buy avec postxid est classé comme clôture short, pas comme ouverture absente');
expect(true, strpos($shortCloseReport['problemTransactions'][0]['details'] ?? '', 'postxid=présent') !== false
    && strpos($shortCloseReport['problemTransactions'][0]['details'], 'closing=présent') !== false,
    'Le tableau explique le rejet avec des marqueurs de présence sans divulguer leurs identifiants');

$partialMarginLedger = [
    'D' => movement('2018-01-01T10:00:00Z', 'D', 'deposit', 'ZEUR', '100', '100'),
    'M-OPEN' => movement('2018-03-01T10:00:00Z', 'M-OPEN', 'margin', 'ZEUR', '0', '99.99', '0.01'),
    'M-CLOSE' => movement('2018-03-02T10:00:00Z', 'M-CLOSE', 'margin', 'ZEUR', '5', '104.97', '0.02'),
];
$partialMarginTrades = [
    'OPEN' => (object) [
        'time' => (string) (new DateTimeImmutable('2018-03-01T10:00:00Z'))->getTimestamp(),
        'type' => 'buy', 'pair' => 'XXBTZEUR', 'vol' => '0.5', 'cost' => '50',
        'fee' => '0.05', 'margin' => '20', 'ledgers' => ['M-OPEN'],
    ],
    'CLOSE' => (object) [
        'time' => (string) (new DateTimeImmutable('2018-03-02T10:00:00Z'))->getTimestamp(),
        'type' => 'sell', 'pair' => 'XXBTZEUR', 'vol' => '0.25', 'cost' => '20',
        'fee' => '0.02', 'margin' => '10', 'postxid' => 'OPEN', 'ledgers' => ['M-CLOSE'],
    ],
];
$partialMarginReport = TaxReport::summarize(
    $partialMarginLedger,
    $openingReportDate,
    true,
    $price,
    null,
    $partialMarginTrades,
    $marginPairAssets
);
expect([true, null, 'noSales', 25.025, 250.0], [
    $partialMarginReport['marginReconciled'], $partialMarginReport['openingBasisReason'],
    $partialMarginReport['years'][0]['status'], $partialMarginReport['years'][0]['basis'],
    $partialMarginReport['years'][1]['value'],
], 'Une clôture partielle avant 2019 réduit le coût reporté et conserve la quantité virtuelle restante');

echo "Bilan fiscal : OK\n";
