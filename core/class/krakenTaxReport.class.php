<?php

namespace Jeedom\Kraken;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use stdClass;

require_once __DIR__ . '/krakenMarket.class.php';

final class TaxReport
{
    private const FIRST_TAX_YEAR = 2019;
    private const STAKING_TRANSFER_MAX_DELAY = 120;
    private const EXCHANGE_TYPES = ['trade', 'spend', 'receive'];
    private const OTHER_FIAT = ['AED', 'ARS', 'AUD', 'BRL', 'CAD', 'CHF', 'CNY', 'GBP', 'HKD', 'INR',
        'JPY', 'KRW', 'MXN', 'NZD', 'PLN', 'SGD', 'TRY', 'USD', 'ZAR'];

    /**
     * @param callable(string, float): ?float $quote
     * @param (callable(string): void)|null $onDiagnostic
     */
    public static function summarize(
        array $ledger,
        DateTimeImmutable $asOf,
        bool $exclusive,
        callable $quote,
        ?callable $onDiagnostic = null,
        array $marginTrades = [],
        array $tradePairAssets = [],
        bool $archiveValuations = false,
        bool $ledgerReporting = false
    ): array
    {
        $paris = new DateTimeZone('Europe/Paris');
        $asOf = $asOf->setTimezone($paris);
        $cutoff = (float) $asOf->format('U.u');
        $currentYear = (int) $asOf->format('Y');
        $firstYear = $currentYear;
        $normalizedLedger = [];
        foreach (array_reverse($ledger, true) as $ledgerId => $entry) {
            $entry = self::validate($entry);
            if ($entry->time > $cutoff) {
                continue;
            }
            $entry->_ledgerId = (string) $ledgerId;
            $normalizedLedger[(string) $ledgerId] = $entry;
        }
        [$marginGroups, $coveredLedgerIds, $marginReason, $problemTransactions] = $ledgerReporting
            ? [[], [], null, []]
            : self::marginTradeGroups($normalizedLedger, $marginTrades, $tradePairAssets, $cutoff, $onDiagnostic);
        [$delistingIds, $delistingConversions] = self::delistingConversionGroups($normalizedLedger, $coveredLedgerIds);
        [$stakingPairs, $unmatchedTransfers] = self::stakingTransferGroups($normalizedLedger, $coveredLedgerIds);
        $stakingTransferIds = $delayedStakingIds = $stakingAliases = $stakingTransfers = [];
        foreach ($stakingPairs as [$debit, $credit, $asset]) {
            $stakingTransferIds[$debit->_ledgerId] = $debit->_ledgerId;
            // Apply both sides together when they share an instant, including when a sale has that timestamp.
            $sameTime = (float) $credit->time === (float) $debit->time
                || ($debit->asset === $credit->asset && $debit->subtype === 'migration');
            $stakingTransferIds[$credit->_ledgerId] = $sameTime ? $debit->_ledgerId : $credit->_ledgerId;
            if (!$sameTime) {
                $delayedStakingIds[$credit->_ledgerId] = $delayedStakingIds[$debit->_ledgerId] = $debit->_ledgerId;
            }
            if ($debit->asset !== $credit->asset) {
                $stakingAliases[$debit->asset] = $stakingAliases[$credit->asset] = $asset;
            }
            $time = max((float) $debit->time, (float) $credit->time);
            $date = (new DateTimeImmutable('@' . (int) $time))->setTimezone($paris);
            $stakingTransfers[] = [
                '_time' => $time, 'date' => $date->format('d/m/Y H:i:s'), 'year' => (int) $date->format('Y'),
                'asset' => $asset, 'amount' => self::decimalMagnitude($credit->_reportedAmounts['amount']),
                'debitAsset' => $debit->asset, 'creditAsset' => $credit->asset,
            ];
        }
        usort($stakingTransfers, static function (array $a, array $b): int { return $a['_time'] <=> $b['_time']; });
        foreach ($stakingTransfers as &$transfer) {
            unset($transfer['_time']);
        }
        unset($transfer);
        $groups = [];
        foreach ($normalizedLedger as $ledgerId => $entry) {
            $exchange = in_array($entry->type, self::EXCHANGE_TYPES, true);
            if ($entry->type === 'settled') {
                $groups['settled:' . $entry->refid][] = $entry;
            } elseif ($exchange) {
                $groups['trade:' . $entry->refid][] = $entry;
            } elseif (isset($delistingIds[$ledgerId])) {
                $key = 'delisting:' . $delistingIds[$ledgerId] . ':' . sprintf('%.17g', (float) $entry->time);
                $groups[$key][] = $entry;
            } elseif (isset($stakingTransferIds[$ledgerId])) {
                $groups['staking:' . $stakingTransferIds[$ledgerId]][] = $entry;
            } else {
                $groups['ledger:' . $ledgerId] = [$entry];
            }
        }
        foreach ($marginGroups as $id => $group) {
            $groups['margin:' . $id] = array_map(static function (stdClass $entry): stdClass {
                return self::validate($entry);
            }, $group);
        }
        uasort($groups, static function (array $a, array $b): int { return $a[0]->time <=> $b[0]->time; });
        $byYear = [];
        foreach ($groups as $group) {
            $date = (new DateTimeImmutable('@' . (int) $group[0]->time))->setTimezone($paris);
            $year = (int) $date->format('Y');
            $firstYear = min($firstYear, $year);
            $byYear[$year][] = [$date, $group];
        }

        $balances = [];
        $stakingInFlight = [];
        $delistingInFlight = [];
        $basis = 0.0;
        $openingCosts = [];
        $openingCostProblems = [];
        $marginHoldings = [];
        $openingBasisReason = null;
        $historyProblem = null;
        $balanceProblem = null;
        $basisProblem = null;
        $snapshots = [];
        $rows = [];
        $cryptoTransfers = [];
        $creditsByKind = ['stakingRewards' => [], 'airdrops' => []];
        $marginSummary = [];
        $fiscalReview = [];
        foreach (range($firstYear, $currentYear) as $year) {
            $fiscalYear = $year >= self::FIRST_TAX_YEAR;
            if ($year === self::FIRST_TAX_YEAR) {
                foreach ($openingCosts as $asset => $cost) {
                    if ($cost['total'] === null) {
                        $basisProblem = $basisProblem ?? sprintf(
                            __('Vente partielle avant 2019 : coût des unités restantes indéterminé (%s)', __FILE__),
                            $asset
                        );
                        foreach ($openingCostProblems[$asset] ?? [] as $problem) {
                            $problemTransactions[] = $problem;
                        }
                    } else {
                        $basis += $cost['total'];
                    }
                }
                $openingBasisReason = $historyProblem ?? $basisProblem;
            }
            $row = ['year' => $year, 'provisional' => $year === $currentYear, 'deposits' => 0.0, 'withdrawals' => 0.0,
                'purchases' => 0.0, 'proceeds' => 0.0, 'fees' => 0.0, 'sales' => [], 'gain' => null, 'recovered' => null,
                'basis' => null, 'value' => null, 'valueReason' => null, 'partialValue' => null, 'missingRates' => [],
                'status' => 'noSales', 'reason' => null];
            $annualCredits = [];
            $recovered = $gain = 0.0;
            foreach ($byYear[$year] ?? [] as [$date, $group]) {
                $time = (float) $group[0]->time;
                $after = $balances;
                $groupProblems = [];
                $marginSynthetic = (bool) ($group[0]->_marginSynthetic ?? false);
                if (!$marginSynthetic) {
                    if (count($group) === 2 && $group[0]->asset === $group[1]->asset && $group[0]->subtype === 'migration'
                        && isset($stakingTransferIds[$group[0]->_ledgerId])) {
                        // Same-asset legs can arrive in either order at the same timestamp.
                        $opening = $after[$group[0]->asset] ?? 0.0;
                        if (!self::ledgerBalanceMatches($group[0], $opening) && self::ledgerBalanceMatches($group[1], $opening)) {
                            $group = array_reverse($group);
                        }
                    }
                    foreach ($group as $entry) {
                        if (!self::ledgerBalanceMatches($entry, $after[$entry->asset] ?? 0.0)) {
                            $balanceProblem = $balanceProblem ?? __('Soldes du registre non réconciliés', __FILE__) . ' (' . $entry->asset . ', ' . $date->format('d/m/Y') . ')';
                            $historyProblem = $historyProblem ?? $balanceProblem;
                            $groupProblems[] = __('Solde du registre non réconcilié', __FILE__) . ' (' . $entry->asset . ')';
                        }
                        $after[$entry->asset] = $entry->balance;
                    }
                }
                $credit = self::cryptoCredit($group[0]);
                if ($credit !== null) {
                    [$kind, $asset] = $credit;
                    $total = $annualCredits[$kind][$asset] ?? ['year' => $year, 'provisional' => $row['provisional'],
                        'asset' => $asset, 'count' => 0, 'amount' => '0'];
                    $total['count']++;
                    $total['amount'] = self::addRewardAmounts($total['amount'], $group[0]->_reportedAmounts['amount']);
                    $annualCredits[$kind][$asset] = $total;
                }

                $taxGroup = array_values(array_filter($group, static function (stdClass $entry) use ($coveredLedgerIds): bool {
                    return !isset($coveredLedgerIds[$entry->_ledgerId ?? '']);
                }));
                if ($taxGroup === []) {
                    if ($groupProblems !== []) {
                        $problemTransactions[] = self::ledgerProblem($group, implode(' ; ', array_unique($groupProblems)));
                    }
                    $balances = $after;
                    continue;
                }
                $first = $taxGroup[0];
                if (isset($delistingIds[$first->_ledgerId ?? ''])) {
                    foreach ($taxGroup as $entry) {
                        $pairId = $delistingIds[$entry->_ledgerId];
                        if (isset($delistingInFlight[$pairId])) {
                            unset($delistingInFlight[$pairId]);
                        } else {
                            $delistingInFlight[$pairId] = true;
                        }
                    }
                    if ($groupProblems !== []) {
                        $problemTransactions[] = self::ledgerProblem($taxGroup, implode(' ; ', array_unique($groupProblems)));
                    }
                    $balances = $after;
                    continue;
                }
                if (isset($stakingTransferIds[$first->_ledgerId ?? ''])) {
                    $pairId = $delayedStakingIds[$first->_ledgerId] ?? null;
                    if ($pairId !== null) {
                        // Between postings, undo the first leg for valuation only. The ledger stays unchanged.
                        if (isset($stakingInFlight[$pairId])) {
                            unset($stakingInFlight[$pairId]);
                        } else {
                            $stakingInFlight[$pairId] = [$stakingAliases[$first->asset], -$first->amount];
                        }
                    }
                    if ($groupProblems !== []) {
                        $problemTransactions[] = self::ledgerProblem($taxGroup, implode(' ; ', array_unique($groupProblems)));
                    }
                    $balances = $after;
                    continue;
                }
                $cryptoFunding = count($taxGroup) === 1 && $first->aclass === 'currency' && $first->fee >= 0
                    && !self::isFiatAsset(Market::underlyingAsset($first->asset))
                    && (($first->type === 'deposit' && $first->amount > 0) || ($first->type === 'withdrawal' && $first->amount < 0));
                if ($cryptoFunding) {
                    $cryptoTransfers[] = ['date' => $date->format('d/m/Y H:i:s'), 'type' => $first->type,
                        'asset' => $first->asset, 'amount' => abs($first->amount), 'fee' => $first->fee];
                }
                $rejection = '';
                if ($cryptoFunding) {
                    $basisProblem = $basisProblem ?? __('Dépôt ou retrait crypto : contrepartie externe et capital fiscal à vérifier', __FILE__)
                        . ' (' . $date->format('d/m/Y') . ')';
                } elseif (count($taxGroup) === 1 && self::isEuro($first) && in_array($first->type, ['deposit', 'withdrawal'], true)) {
                    if ($first->type === 'deposit' && $first->amount > 0) {
                        $row['deposits'] += $first->amount;
                    } elseif ($first->type === 'withdrawal' && $first->amount < 0) {
                        $row['withdrawals'] -= $first->amount;
                    } else {
                        $historyProblem = $historyProblem ?? __('Mouvement EUR non reconnu', __FILE__) . ' (' . $date->format('d/m/Y') . ')';
                        $groupProblems[] = __('Mouvement EUR non reconnu', __FILE__);
                    }
                } elseif ($ledgerReporting && self::isEuroMarginSettlement($taxGroup)) {
                    $reason = __('Règlement de marge : coût fiscal des cryptos reçues à vérifier', __FILE__);
                    $basisProblem = $basisProblem ?? $reason . ' (' . $date->format('d/m/Y') . ')';
                    $fiscalReview[] = self::ledgerProblem($taxGroup, $reason);
                } elseif ($ledgerReporting && count($taxGroup) === 1 && $first->aclass === 'currency'
                    && (($first->type === 'margin' && self::isFiatAsset($first->asset))
                        || ($first->type === 'rollover' && self::isFiatAsset($first->asset) && $first->amount === 0.0))) {
                    $asset = $first->asset;
                    $summary = $marginSummary[$year][$asset] ?? ['year' => $year, 'provisional' => $row['provisional'],
                        'asset' => $asset, 'count' => 0, 'gross' => 0.0, 'fees' => 0.0, 'rollover' => 0.0, 'net' => 0.0];
                    $summary['count']++;
                    $summary['gross'] += $first->amount;
                    $summary[$first->type === 'rollover' ? 'rollover' : 'fees'] += $first->fee;
                    $summary['net'] += $first->amount - $first->fee;
                    $marginSummary[$year][$asset] = $summary;
                    $basisProblem = $basisProblem ?? __('Opérations sur marge : résultat séparé, traitement fiscal à vérifier', __FILE__);
                } elseif ($ledgerReporting && count($taxGroup) === 1 && $first->type === 'transfer' && $first->aclass === 'currency'
                    && $first->amount > 0 && $first->fee === 0.0 && !self::isFiatAsset(Market::underlyingAsset($first->asset))) {
                    $reason = __('Crédit crypto non rapproché : origine et capital fiscal à vérifier', __FILE__);
                    $basisProblem = $basisProblem ?? $reason . ' (' . $date->format('d/m/Y') . ')';
                    $groupProblems[] = $reason;
                    if ($onDiagnostic !== null) {
                        $onDiagnostic(self::describeUnsupportedOperation($date, $reason, $group));
                    }
                } elseif (($credit[0] ?? null) === 'airdrops') {
                    $basisProblem = $basisProblem ?? sprintf(__('Airdrop : capital fiscal à vérifier (%s, %s)', __FILE__),
                        $credit[1], $date->format('d/m/Y'));
                } elseif ($credit !== null) {
                    if ($historyProblem === null) {
                        $reason = __('Récompense de staking ou Earn : traitement fiscal non pris en charge', __FILE__);
                        $historyProblem = $reason . ' (' . $date->format('d/m/Y') . ')';
                        if ($onDiagnostic !== null) {
                            $onDiagnostic(self::describeUnsupportedOperation($date, $reason, $group));
                        }
                    }
                } elseif (($exchange = self::exchange($taxGroup, $rejection)) !== null) {
                    [$out, $in] = $exchange;
                    if (self::isEuro($out)) {
                        $cost = -$out->amount + $out->fee;
                        $row['purchases'] += $cost;
                        if ($fiscalYear) {
                            $basis += $cost;
                        } else {
                            $unitCost = $cost / ($in->amount - $in->fee);
                            $asset = $stakingAliases[$in->asset] ?? $in->asset;
                            $previous = $openingCosts[$asset] ?? ['total' => 0.0, 'unit' => $unitCost];
                            $openingCosts[$asset] = [
                                'total' => $previous['total'] === null ? null : $previous['total'] + $cost,
                                'unit' => $previous['unit'] === $unitCost ? $unitCost : null,
                            ];
                        }
                    } elseif (self::isEuro($in)) {
                        $asset = $stakingAliases[$out->asset] ?? $out->asset;
                        $price = $in->amount / -$out->amount;
                        $fee = $in->fee + $out->fee * $price;
                        $row['proceeds'] += $in->amount - $fee;
                        $row['fees'] += $fee;
                        if (!$fiscalYear) {
                            $remaining = (self::mergeStakedBalances($after, $stakingAliases, $stakingInFlight)[$asset] ?? 0.0)
                                + (self::mergeStakedBalances($marginHoldings, $stakingAliases)[$asset] ?? 0.0)
                                - (($marginSynthetic && (bool) ($out->_marginVirtual ?? false)) ? abs($out->amount) : 0.0);
                            if ($remaining <= 1e-10) {
                                unset($openingCosts[$asset]);
                                unset($openingCostProblems[$asset]);
                            } elseif (isset($openingCosts[$asset])) {
                                $openingCosts[$asset]['total'] = $openingCosts[$asset]['unit'] === null
                                    ? null : $openingCosts[$asset]['unit'] * $remaining;
                                if ($openingCosts[$asset]['total'] === null) {
                                    $openingCostProblems[$asset][] = self::ledgerProblem($taxGroup, sprintf(
                                        __('Vente partielle avant 2019 : coût des unités restantes indéterminé (%s)', __FILE__),
                                        $asset
                                    ));
                                }
                            }
                            $balances = $after;
                        } else {
                            $sale = ['date' => $date->format('d/m/Y H:i:s'), 'asset' => $out->asset, 'gross' => $in->amount,
                                'fee' => $fee, 'net' => $in->amount - $fee, 'portfolio' => null, 'basis' => null,
                                'recovered' => null, 'gain' => null, 'walletValue' => null, 'composition' => null];
                            if ($delistingInFlight !== []) {
                                $reason = __('Cession pendant une conversion de delisting : valorisation du portefeuille à vérifier', __FILE__);
                                $basisProblem = $basisProblem ?? $reason . ' (' . $sale['date'] . ')';
                                $groupProblems[] = $reason;
                            }
                            $canCalculateGain = $exclusive && $historyProblem === null && $basisProblem === null;
                            $value = null;
                            if ($balanceProblem === null && $delistingInFlight === []) {
                                $valuationBalances = $balances;
                                foreach ($marginHoldings as $marginAsset => $amount) {
                                    $valuationBalances[$marginAsset] = ($valuationBalances[$marginAsset] ?? 0.0) + $amount;
                                }
                                $valuationBalances = self::mergeStakedBalances($valuationBalances, $stakingAliases, $stakingInFlight);
                                $sale['composition'] = self::portfolioComposition($valuationBalances);
                                if ($canCalculateGain || ($archiveValuations && $historyProblem === null)) {
                                    $value = self::portfolioValue($valuationBalances, $time, $quote, [$asset => $price]);
                                    if ($value !== null && $value >= $in->amount - 1e-8 && $value > 0) {
                                        $sale['walletValue'] = $value;
                                    }
                                }
                            }
                            if ($canCalculateGain) {
                                if ($value === null || $value < $in->amount - 1e-8 || $value <= 0 || $fee > $in->amount) {
                                    $basisProblem = __('Valorisation EUR ou montant de cession indisponible ou incohérent', __FILE__) . ' (' . $sale['date'] . ')';
                                    $groupProblems[] = $basisProblem;
                                } else {
                                    $sale['portfolio'] = $value;
                                    $sale['basis'] = $basis;
                                    // Le ratio sur le portefeuille utilise le prix avant frais.
                                    $sale['recovered'] = $basis * min(1.0, $in->amount / $value);
                                    $sale['gain'] = $sale['net'] - $sale['recovered'];
                                    $basis -= $sale['recovered'];
                                    $recovered += $sale['recovered'];
                                    $gain += $sale['gain'];
                                }
                            }
                            $row['sales'][] = $sale;
                        }
                    } elseif ($out->fee > 0 || $in->fee > 0) {
                        $reason = __('Échange crypto-crypto reconnu : traitement fiscal des frais à vérifier', __FILE__);
                        $basisProblem = $basisProblem ?? $reason . ' (' . $date->format('d/m/Y') . ')';
                        $fiscalReview[] = self::ledgerProblem($taxGroup, $reason);
                    } elseif (!$fiscalYear) {
                        $basisProblem = $basisProblem ?? __('Capital au 01/01/2019 à reconstituer : échange crypto-crypto antérieur', __FILE__) . ' (' . $date->format('d/m/Y') . ')';
                        $groupProblems[] = __('Capital au 01/01/2019 à reconstituer : échange crypto-crypto antérieur', __FILE__);
                    }
                } else {
                    $hasMarginEntry = array_filter($taxGroup, static function (stdClass $entry): bool {
                        return $entry->type === 'margin' || in_array($entry->subtype, ['margin', 'trademargin'], true);
                    }) !== [];
                    $unreconciledMargin = $marginReason !== null && $hasMarginEntry;
                    $isMarginLedger = array_filter($taxGroup, static function (stdClass $entry): bool {
                        return $entry->type === 'margin';
                    }) !== [];
                    $reason = $unreconciledMargin
                        ? ($isMarginLedger ? sprintf(__('Rapprochement global non validé : %s', __FILE__), $marginReason) : $marginReason)
                        : ($unmatchedTransfers[$first->_ledgerId ?? ''] ?? $rejection);
                    $groupProblems[] = $reason;
                    if ($onDiagnostic !== null && ($first->type === 'transfer' || $historyProblem === null)) {
                        $onDiagnostic(self::describeUnsupportedOperation($date, $reason, $group));
                    }
                    if ($historyProblem === null) {
                        $historyProblem = $unreconciledMargin ? $marginReason
                            : __('Opération non prise en charge', __FILE__) . ' (' . $first->type . ', ' . $date->format('d/m/Y') . ')';
                    }
                }
                if ($groupProblems !== []) {
                    $problemTransactions[] = self::ledgerProblem($taxGroup, implode(' ; ', array_unique($groupProblems)));
                    if ($ledgerReporting && $first->type === 'transfer' && $onDiagnostic !== null) {
                        $onDiagnostic(sprintf(
                            __('Bilan fiscal : détail transfert à vérifier — date UTC=%s ; asset=%s ; subtype=%s ; amount=%s ; fee=%s ; balance=%s ; référence anonymisée=%s.', __FILE__),
                            gmdate('d/m/Y H:i:s', (int) $first->time), $first->asset, $first->subtype,
                            $first->_reportedAmounts['amount'], $first->_reportedAmounts['fee'],
                            $first->_reportedBalance, substr(hash('sha256', $first->refid), 0, 12)
                        ));
                    }
                }
                if ($marginSynthetic && (bool) ($group[0]->_marginVirtual ?? false)) {
                    $asset = $group[0]->_marginBaseAsset;
                    $quantity = (float) $group[0]->_marginVolume;
                    $marginHoldings[$asset] = ($marginHoldings[$asset] ?? 0.0)
                        + ($group[0]->_marginSide === 'buy' ? $quantity : -$quantity);
                    if ($marginHoldings[$asset] <= 1e-10) {
                        unset($marginHoldings[$asset]);
                    }
                }
                $balances = $after;
            }
            $row['reason'] = $historyProblem ?? ($fiscalYear ? $basisProblem : null);
            if (!$fiscalYear) {
                $row['status'] = 'historical';
            } elseif ($row['reason'] !== null) {
                $row['status'] = 'incomplete';
            } elseif (!$exclusive) {
                $row['status'] = 'unconfirmed';
            } else {
                $row['basis'] = $basis;
                $row['gain'] = $gain;
                $row['recovered'] = $recovered;
                if ($row['sales'] !== []) {
                    $row['status'] = round($row['proceeds'], 8) <= 305 ? 'exempt'
                        : (round($gain, 2) > 0 ? 'profit' : (round($gain, 2) < 0 ? 'loss' : 'zero'));
                }
            }
            if ($balanceProblem === null && $delistingInFlight === []) {
                $snapshots[$year] = $balances;
                foreach ($marginHoldings as $asset => $amount) {
                    $snapshots[$year][$asset] = ($snapshots[$year][$asset] ?? 0.0) + $amount;
                }
                if ($stakingInFlight !== []) {
                    $snapshots[$year] = self::mergeStakedBalances($snapshots[$year], $stakingAliases, $stakingInFlight);
                }
            } else {
                $row['valueReason'] = $balanceProblem
                    ?? __('Conversion de delisting en cours à la date de valorisation', __FILE__);
            }
            $row['composition'] = isset($snapshots[$year]) ? self::portfolioComposition($snapshots[$year]) : null;
            $rows[$year] = $row;
            foreach ($annualCredits as $kind => $byAsset) {
                ksort($byAsset, SORT_STRING);
                $creditsByKind[$kind][] = array_values($byAsset);
            }
        }

        // Priorité aux cours nécessaires aux cessions ; la valeur au 31/12 est indicative.
        foreach (array_reverse($snapshots, true) as $year => $snapshot) {
            $time = $year === $currentYear ? $cutoff
                : (float) (new DateTimeImmutable(($year + 1) . '-01-01', $paris))->getTimestamp() - 0.000001;
            $missing = [];
            $value = self::portfolioValue($snapshot, $time, static function (string $asset, float $time) use ($quote): ?float {
                return $quote($asset, $time, true);
            }, [], $missing);
            $rows[$year]['missingRates'] = $missing;
            if ($missing !== []) {
                $rows[$year]['partialValue'] = $value;
                $rows[$year]['valueReason'] = __('Cours EUR indisponible pour au moins un actif', __FILE__);
            } elseif ($value === null) {
                $rows[$year]['valueReason'] = __('Valorisation EUR incohérente', __FILE__);
            } else {
                $rows[$year]['value'] = $value;
            }
        }
        usort($problemTransactions, static function (array $a, array $b): int {
            return $b['_time'] <=> $a['_time'];
        });
        foreach ($problemTransactions as &$problem) {
            unset($problem['_time']);
        }
        unset($problem);
        foreach ($fiscalReview as &$operation) {
            unset($operation['_time']);
        }
        unset($operation);
        return ['asOf' => $asOf->format('d/m/Y H:i:s'), 'years' => array_values(array_reverse($rows, true)),
            'openingBasisReason' => $openingBasisReason,
            'marginReconciled' => $marginGroups !== [],
            'problemTransactions' => $problemTransactions,
            'cryptoTransfers' => array_reverse($cryptoTransfers),
            'stakingRewards' => array_merge([], ...array_reverse($creditsByKind['stakingRewards'])),
            'airdrops' => array_merge([], ...array_reverse($creditsByKind['airdrops'])),
            'marginSummary' => array_merge([], ...array_map('array_values', array_reverse($marginSummary, true))),
            'fiscalReview' => array_reverse($fiscalReview),
            'stakingTransfers' => $stakingTransfers,
            'delistingConversions' => $delistingConversions];
    }

    private static function cryptoCredit(stdClass $entry): ?array
    {
        if ($entry->aclass !== 'currency' || $entry->amount <= 0
            || !in_array($entry->type, ['staking', 'earn'], true)
            || !(in_array($entry->subtype, ['reward', 'airdrop'], true) || ($entry->type === 'staking' && $entry->subtype === ''))) {
            return null;
        }
        $asset = strtoupper(Market::underlyingAsset($entry->asset));
        if (self::isFiatAsset($asset)) {
            return null;
        }
        return [$entry->subtype === 'airdrop' ? 'airdrops' : 'stakingRewards', $asset];
    }

    private static function isFiatAsset(string $asset): bool
    {
        $fiat = array_merge(['EUR'], self::OTHER_FIAT);
        return in_array($asset, $fiat, true) || ($asset[0] === 'Z' && in_array(substr($asset, 1), $fiat, true));
    }

    private static function mergeStakedBalances(array $balances, array $aliases, array $inFlight = []): array
    {
        foreach ($aliases as $alias => $asset) {
            if ($alias !== $asset && isset($balances[$alias])) {
                $balances[$asset] = ($balances[$asset] ?? 0.0) + $balances[$alias];
                unset($balances[$alias]);
            }
        }
        foreach ($inFlight as [$asset, $adjustment]) {
            $balances[$asset] = ($balances[$asset] ?? 0.0) + $adjustment;
        }
        return $balances;
    }

    private static function addRewardAmounts(string $total, string $amount): string
    {
        // Add the Kraken decimals as integers at a common scale, without rounding small rewards.
        [$whole, $fraction] = array_pad(explode('.', $total, 2), 2, '');
        [$amountWhole, $amountFraction] = array_pad(explode('.', $amount, 2), 2, '');
        $scale = max(strlen($fraction), strlen($amountFraction));
        $left = $whole . str_pad($fraction, $scale, '0');
        $right = $amountWhole . str_pad($amountFraction, $scale, '0');
        $sum = '';
        $carry = 0;
        for ($i = strlen($left) - 1, $j = strlen($right) - 1; $i >= 0 || $j >= 0 || $carry > 0; $i--, $j--) {
            $digit = $carry + ($i >= 0 ? (int) $left[$i] : 0) + ($j >= 0 ? (int) $right[$j] : 0);
            $sum .= (string) ($digit % 10);
            $carry = intdiv($digit, 10);
        }
        $sum = strrev($sum);
        return $scale === 0 ? (ltrim($sum, '0') ?: '0')
            : (ltrim(substr($sum, 0, -$scale), '0') ?: '0') . '.' . substr($sum, -$scale);
    }

    private static function stakingTransferGroups(array $ledger, array $coveredLedgerIds): array
    {
        $byReference = [];
        $byTime = [];
        $byMigrationTime = [];
        $eligible = [];
        $unmatched = [];
        foreach ($ledger as $entry) {
            $byReference[$entry->refid][] = $entry;
            if ($entry->type !== 'transfer' || isset($coveredLedgerIds[$entry->_ledgerId])
                || in_array($entry->subtype, ['margin', 'trademargin'], true)) {
                continue;
            }
            $asset = strtoupper(Market::underlyingAsset($entry->asset));
            $asset = $asset === 'XETH' ? 'ETH' : $asset;
            $amount = self::decimalMagnitude($entry->_reportedAmounts['amount']);
            if ($entry->aclass !== 'currency' || self::isFiatAsset($asset)) {
                $unmatched[$entry->_ledgerId] = __('Transfert non rapproché : actif non crypto ou classe non prise en charge', __FILE__);
            } elseif ($amount === '0' || self::decimalMagnitude($entry->_reportedAmounts['fee']) !== '0') {
                $unmatched[$entry->_ledgerId] = __('Transfert non rapproché : montant nul ou frais non nuls', __FILE__);
            } else {
                $eligible[$entry->_ledgerId] = [$asset, $amount];
                $unmatched[$entry->_ledgerId] = __('Transfert non rapproché : aucune contrepartie compatible', __FILE__);
                $key = sprintf('%.17g|%s|%s', (float) $entry->time, $asset, $amount);
                $byTime[$key][] = $entry;
                if ($entry->subtype === 'migration') {
                    $key = sprintf('%.0f|%s|%s', floor((float) $entry->time), $entry->asset, $amount);
                    $byMigrationTime[$key][] = $entry;
                }
            }
        }

        $pairs = [];
        foreach ($byReference as $entries) {
            if (count($entries) !== 2) {
                continue;
            }
            [$first, $second] = $entries;
            if (in_array($first->subtype, ['spottostaking', 'stakingfromspot'], true)
                && in_array($second->subtype, ['spottostaking', 'stakingfromspot'], true)
                && ($pair = self::stakingTransferPair($first, $second, $eligible)) !== null) {
                $pairs[] = $pair;
                unset($unmatched[$first->_ledgerId], $unmatched[$second->_ledgerId]);
            }
        }
        $ambiguous = [];
        foreach (array_merge(array_values($byMigrationTime), array_values($byTime)) as $entries) {
            $remaining = array_values(array_filter($entries, static function (stdClass $entry) use ($unmatched, $ambiguous): bool {
                return isset($unmatched[$entry->_ledgerId]) && !isset($ambiguous[$entry->_ledgerId]);
            }));
            if (count($remaining) > 2) {
                foreach ($remaining as $entry) {
                    $ambiguous[$entry->_ledgerId] = true;
                    $unmatched[$entry->_ledgerId] = __('Transfert non rapproché : plusieurs écritures candidates au même instant', __FILE__);
                }
            } elseif (count($remaining) === 2) {
                [$first, $second] = $remaining;
                $pair = self::stakingTransferPair($first, $second, $eligible);
                if ($pair !== null) {
                    $pairs[] = $pair;
                    unset($unmatched[$first->_ledgerId], $unmatched[$second->_ledgerId]);
                }
            }
        }

        $byAssetAmount = [];
        foreach ($ledger as $entry) {
            $id = $entry->_ledgerId;
            if (!isset($eligible[$id], $unmatched[$id])) {
                continue;
            }
            $expectedSubtype = $entry->_reportedAmounts['amount'][0] === '-' ? 'spottostaking' : 'stakingfromspot';
            if ($entry->subtype === $expectedSubtype) {
                [$asset, $amount] = $eligible[$id];
                $byAssetAmount[$asset . '|' . $amount][] = $entry;
            }
        }
        foreach ($byAssetAmount as $entries) {
            usort($entries, static function (stdClass $a, stdClass $b): int { return (float) $a->time <=> (float) $b->time; });
            $counts = $nearbyPairs = [];
            $count = count($entries);
            for ($i = 0; $i < $count; $i++) {
                $first = $entries[$i];
                for ($j = $i + 1; $j < $count; $j++) {
                    $second = $entries[$j];
                    if ((float) $second->time - (float) $first->time > self::STAKING_TRANSFER_MAX_DELAY) {
                        break;
                    }
                    $pair = self::stakingTransferPair($first, $second, $eligible);
                    if ($pair !== null) {
                        foreach ([$first, $second] as $entry) {
                            $id = $entry->_ledgerId;
                            $counts[$id] = ($counts[$id] ?? 0) + 1;
                            $nearbyPairs[$id] = $pair;
                        }
                    }
                }
            }
            foreach ($counts as $id => $candidateCount) {
                [$debit, $credit] = $nearbyPairs[$id];
                if ($candidateCount > 1 || $counts[$debit->_ledgerId] > 1 || $counts[$credit->_ledgerId] > 1) {
                    $unmatched[$id] = __('Transfert non rapproché : plusieurs contreparties de staking dans le délai autorisé', __FILE__);
                } elseif (isset($unmatched[$id])) {
                    $pairs[] = $nearbyPairs[$id];
                    unset($unmatched[$debit->_ledgerId], $unmatched[$credit->_ledgerId]);
                }
            }
        }
        return [$pairs, $unmatched];
    }

    private static function stakingTransferPair(stdClass $first, stdClass $second, array $eligible): ?array
    {
        $sameAssetMigration = $first->subtype === 'migration' && $second->subtype === 'migration'
            && $first->asset === $second->asset
            && abs((float) $first->time - (float) $second->time) <= 0.001
            && floor((float) $first->time) === floor((float) $second->time);
        if (!$sameAssetMigration && (float) $first->time !== (float) $second->time
            && ($first->subtype === 'migration' || $second->subtype === 'migration')) {
            return null;
        }
        if (!isset($eligible[$first->_ledgerId], $eligible[$second->_ledgerId])
            || $eligible[$first->_ledgerId] !== $eligible[$second->_ledgerId]
            || $first->subtype === 'delistingconversion' || $second->subtype === 'delistingconversion'
            || (strcasecmp($first->asset, $second->asset) === 0 && !$sameAssetMigration)) {
            return null;
        }
        $firstDebit = $first->_reportedAmounts['amount'][0] === '-';
        $secondDebit = $second->_reportedAmounts['amount'][0] === '-';
        if ($firstDebit === $secondDebit) {
            return null;
        }
        $asset = $eligible[$first->_ledgerId][0];
        return $firstDebit ? [$first, $second, $asset] : [$second, $first, $asset];
    }

    private static function ledgerBalanceMatches(stdClass $entry, float $opening): bool
    {
        $expected = $opening + $entry->amount - $entry->fee;
        return $entry->balance >= 0 && abs($expected - $entry->balance) <= max(1e-10, abs($entry->balance) * 1e-14);
    }

    private static function delistingConversionGroups(array $ledger, array $coveredLedgerIds): array
    {
        $debits = $credits = [];
        foreach ($ledger as $entry) {
            if ($entry->type !== 'transfer'
                || $entry->aclass !== 'currency' || isset($coveredLedgerIds[$entry->_ledgerId])
                || self::decimalMagnitude($entry->_reportedAmounts['fee']) !== '0') {
                continue;
            }
            $asset = strtoupper($entry->asset);
            $render = $entry->subtype === 'spotfromfutures'
                && gmdate('Y-m', (int) $entry->time) === '2024-08';
            $stablecoin = $entry->subtype === 'delistingconversion';
            if ((($stablecoin && in_array($asset, ['USDT', 'USDT.F'], true)) || ($render && $asset === 'RNDR')) && $entry->amount < 0) {
                $debits[] = $entry;
            } elseif ((($stablecoin && $asset === 'USDC') || ($render && $asset === 'RENDER')) && $entry->amount > 0) {
                $credits[] = $entry;
            }
        }
        $candidates = [];
        foreach ($debits as $debit) {
            $debitAmount = self::decimalMagnitude($debit->_reportedAmounts['amount']);
            [$whole, $fraction] = array_pad(explode('.', $debitAmount, 2), 2, '');
            $whole = str_pad($whole, 3, '0', STR_PAD_LEFT);
            $onePercent = substr($whole, 0, -2) . '.' . substr($whole, -2) . $fraction;
            foreach ($credits as $credit) {
                if ($debit->subtype !== $credit->subtype) {
                    continue;
                }
                $creditAmount = self::decimalMagnitude($credit->_reportedAmounts['amount']);
                $delay = abs((float) $credit->time - (float) $debit->time);
                $matches = $debit->subtype === 'spotfromfutures'
                    ? $delay <= 10 * 86400 && $creditAmount === $debitAmount
                    : $delay <= 86400
                        && self::compareDecimalAmounts(self::addRewardAmounts($creditAmount, $onePercent), $debitAmount) >= 0
                        && self::compareDecimalAmounts(self::addRewardAmounts($debitAmount, $onePercent), $creditAmount) >= 0;
                if ($matches) {
                    $candidates[$debit->_ledgerId][] = $credit;
                    $candidates[$credit->_ledgerId][] = $debit;
                }
            }
        }
        $covered = $conversions = [];
        foreach ($debits as $debit) {
            $matches = $candidates[$debit->_ledgerId] ?? [];
            if (count($matches) !== 1) {
                continue;
            }
            $credit = $matches[0];
            if (count($candidates[$credit->_ledgerId]) !== 1) {
                continue;
            }
            // This branch handles the post-2019 global acquisition basis, not historical lot conversions.
            $earliest = min((float) $debit->time, (float) $credit->time);
            if ($earliest < (new DateTimeImmutable('2019-01-01', new DateTimeZone('Europe/Paris')))->getTimestamp()) {
                continue;
            }
            $covered[$debit->_ledgerId] = $covered[$credit->_ledgerId] = $debit->_ledgerId;
            $time = max((float) $debit->time, (float) $credit->time);
            $date = (new DateTimeImmutable('@' . (int) $time))->setTimezone(new DateTimeZone('Europe/Paris'));
            $conversions[] = ['_time' => $time, 'date' => $date->format('d/m/Y H:i:s'),
                'debitAsset' => $debit->asset, 'creditAsset' => $credit->asset,
                'debitAmount' => self::decimalMagnitude($debit->_reportedAmounts['amount']),
                'creditAmount' => $credit->_reportedAmounts['amount']];
        }
        usort($conversions, static function (array $a, array $b): int { return $b['_time'] <=> $a['_time']; });
        foreach ($conversions as &$conversion) {
            unset($conversion['_time']);
        }
        unset($conversion);
        return [$covered, $conversions];
    }

    private static function compareDecimalAmounts(string $left, string $right): int
    {
        [$leftWhole, $leftFraction] = array_pad(explode('.', self::decimalMagnitude($left), 2), 2, '');
        [$rightWhole, $rightFraction] = array_pad(explode('.', self::decimalMagnitude($right), 2), 2, '');
        $wholeComparison = strlen($leftWhole) <=> strlen($rightWhole);
        if ($wholeComparison !== 0) {
            return $wholeComparison;
        }
        $scale = max(strlen($leftFraction), strlen($rightFraction));
        return strcmp($leftWhole . str_pad($leftFraction, $scale, '0'), $rightWhole . str_pad($rightFraction, $scale, '0'));
    }

    private static function decimalMagnitude(string $amount): string
    {
        $magnitude = isset($amount[0]) && $amount[0] === '-' ? substr($amount, 1) : $amount;
        [$whole, $fraction] = array_pad(explode('.', $magnitude, 2), 2, '');
        $whole = ltrim($whole, '0') ?: '0';
        $fraction = rtrim($fraction, '0');
        return $fraction === '' ? $whole : $whole . '.' . $fraction;
    }

    private static function ledgerProblem(array $group, string $reason): array
    {
        $movements = [];
        $subtypes = [];
        foreach ($group as $entry) {
            $movements[] = ['asset' => $entry->asset] + $entry->_reportedAmounts;
            if ($entry->subtype !== '') {
                $subtypes[] = self::diagnosticCode($entry->subtype);
            }
        }
        return self::problemTransaction(
            (float) $group[0]->time,
            (bool) ($group[0]->_marginSynthetic ?? false) ? 'TradesHistory' : 'Ledgers',
            implode(' / ', array_unique(array_column($group, 'type'))),
            implode(' / ', array_unique(array_column($group, 'asset'))),
            $reason,
            $movements,
            $subtypes === [] ? '' : sprintf(__('Sous-type Kraken : %s', __FILE__), implode(' / ', array_unique($subtypes)))
        );
    }

    private static function problemTransaction(
        float $time,
        string $source,
        string $type,
        string $asset,
        string $reason,
        array $movements,
        string $details = ''
    ): array
    {
        $problem = ['_time' => $time,
            'date' => (new DateTimeImmutable('@' . (int) $time))->setTimezone(new DateTimeZone('Europe/Paris'))->format('d/m/Y H:i:s'),
            'source' => $source, 'type' => $type, 'asset' => $asset, 'reason' => $reason, 'movements' => $movements];
        if ($details !== '') {
            $problem['details'] = $details;
        }
        return $problem;
    }

    /**
     * Replace only margin executions whose complete ledger linkage and long position are known.
     *
     * @return array{array<string, array<int, stdClass>>, array<string, bool>, ?string, array<int, array>}
     */
    private static function marginTradeGroups(array $ledger, array $trades, array $pairs, float $cutoff, ?callable $onDiagnostic): array
    {
        $marginLedgerIds = [];
        foreach ($ledger as $id => $entry) {
            if ($entry->type === 'margin' || in_array($entry->subtype, ['margin', 'trademargin'], true)) {
                $marginLedgerIds[$id] = true;
            }
        }
        if ($marginLedgerIds === []) {
            return [[], [], null, []];
        }
        $reject = static function (string $reason, ?stdClass $trade = null) use ($onDiagnostic, $pairs): array {
            $time = $trade->time ?? null;
            $date = is_numeric($time) && is_finite((float) $time) && (float) $time >= 0
                ? ' (' . gmdate('d/m/Y H:i:s', (int) $time) . ' UTC)' : '';
            $reason = __('Rapprochement des opérations sur marge impossible', __FILE__) . ' : ' . $reason . $date;
            $details = $trade === null ? '' : self::tradeIndicators($trade);
            if ($onDiagnostic !== null) {
                $context = $trade === null ? '' : sprintf(
                    __(' — sens="%s", paire="%s" ; %s', __FILE__),
                    self::diagnosticCode($trade->type ?? null), self::diagnosticCode($trade->pair ?? null), $details
                );
                $onDiagnostic('Bilan fiscal : ' . $reason . $context . '.');
            }
            $problems = $date === '' ? [] : [self::problemTransaction(
                (float) $time, 'TradesHistory', self::diagnosticCode($trade->type ?? null),
                self::diagnosticCode($trade->pair ?? null), $reason, self::tradeProblemMovements($trade, $pairs), $details
            )];
            return [[], [], $reason, $problems];
        };
        if ($trades === []) {
            return $reject(__('aucune transaction retournée par Kraken pour rapprocher les écritures de marge', __FILE__));
        }

        $ordered = [];
        foreach ($trades as $id => $trade) {
            if (!$trade instanceof stdClass || !is_string($id) || $id === '') {
                return $reject(__('transaction de l’historique invalide', __FILE__));
            }
            $time = $trade->time ?? null;
            if (!is_numeric($time) || !is_finite((float) $time) || (float) $time < 0) {
                return $reject(__('date de transaction invalide', __FILE__), $trade);
            }
            if ((float) $time <= $cutoff && ((is_numeric($trade->margin ?? null) && (float) $trade->margin > 0)
                || !empty($trade->postxid) || in_array($trade->posstatus ?? null, ['open', 'closed'], true)
                || self::isClosingTrade($trade))) {
                $ordered[$id] = $trade;
            }
        }
        if ($onDiagnostic !== null) {
            $onDiagnostic(sprintf(
                __('Bilan fiscal : rapprochement marge — transactions lues : %d ; exécutions de position avant la date du bilan : %d ; écritures de marge à rapprocher : %d.', __FILE__),
                count($trades), count($ordered), count($marginLedgerIds)
            ));
        }
        if ($ordered === []) {
            return $reject(__('aucune exécution de position identifiée dans l’historique des transactions', __FILE__));
        }
        uasort($ordered, static function (stdClass $a, stdClass $b): int {
            return (float) $a->time <=> (float) $b->time;
        });

        $openPositions = [];
        $events = [];
        $covered = [];
        foreach ($ordered as $id => $trade) {
            $time = (float) $trade->time;
            $side = $trade->type ?? null;
            $pair = $trade->pair ?? null;
            $volume = $trade->vol ?? null;
            $cost = $trade->cost ?? null;
            $fee = $trade->fee ?? null;
            $linkedLedgerIds = $trade->ledgers ?? null;
            if (!in_array($side, ['buy', 'sell'], true)) {
                return $reject(__('sens de transaction autre que buy/sell', __FILE__), $trade);
            }
            if (!is_string($pair) || !isset($pairs[$pair])) {
                return $reject(__('paire absente de la liste actuelle des marchés Kraken', __FILE__), $trade);
            }
            foreach (['vol' => $volume, 'cost' => $cost, 'fee' => $fee] as $field => $amount) {
                if (!self::isDecimal($amount) || ($field !== 'fee' && (float) $amount <= 0)) {
                    return $reject(sprintf(__('champ de transaction invalide : %s', __FILE__), $field), $trade);
                }
            }
            if (!is_array($linkedLedgerIds) || $linkedLedgerIds === []) {
                return $reject(__('liens ledgers absents, vides ou de format non pris en charge ; Kraken déprécie ce paramètre', __FILE__), $trade);
            }
            $base = $pairs[$pair]['base'] ?? null;
            $quote = $pairs[$pair]['quote'] ?? null;
            if (!is_string($base) || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,31}\z/', $base)) {
                return $reject(__('actif de base de la paire invalide', __FILE__), $trade);
            }
            if (!is_string($quote) || !in_array($quote, ['EUR', 'ZEUR'], true)) {
                return $reject(__('paire de position non cotée en EUR', __FILE__), $trade);
            }

            $linkedEntries = [];
            foreach ($linkedLedgerIds as $ledgerId) {
                if (!is_string($ledgerId)) {
                    return $reject(__('identifiant de lien ledgers de format invalide', __FILE__), $trade);
                }
                if (!isset($ledger[$ledgerId])) {
                    return $reject(__('une écriture liée à l’exécution est absente du registre retenu', __FILE__), $trade);
                }
                if (isset($covered[$ledgerId])) {
                    return $reject(__('une même écriture est liée plusieurs fois aux exécutions', __FILE__), $trade);
                }
                $covered[$ledgerId] = true;
                $linkedEntries[] = $ledger[$ledgerId];
            }

            $positionId = $trade->postxid ?? null;
            if ($positionId === null || $positionId === '') {
                if (self::isClosingTrade($trade)) {
                    return $reject(__('exécution de clôture sans lien postxid vers l’ouverture', __FILE__), $trade);
                }
                if ($side !== 'buy') {
                    return $reject(__('ouverture de position courte (sell), hors périmètre du calcul', __FILE__), $trade);
                }
                $openPositions[$id] = ['asset' => $base, 'remaining' => (float) $volume];
            } else {
                if ($side === 'buy') {
                    return $reject(__('clôture d’une position courte (buy avec postxid), hors périmètre du calcul', __FILE__), $trade);
                }
                if (!is_string($positionId) || !isset($openPositions[$positionId])) {
                    return $reject(__('ouverture de la position référencée par postxid absente de l’historique reconstruit', __FILE__), $trade);
                }
                if ($side !== 'sell' || $openPositions[$positionId]['asset'] !== $base) {
                    return $reject(__('clôture incompatible avec la position longue reconstruite', __FILE__), $trade);
                }
                if ((float) $volume > $openPositions[$positionId]['remaining'] + 1e-10) {
                    return $reject(__('volume clôturé supérieur au volume restant de la position reconstruite', __FILE__), $trade);
                }
                $openPositions[$positionId]['remaining'] -= (float) $volume;
            }

            $baseLedgerAmount = 0.0;
            foreach ($linkedEntries as $entry) {
                if ($entry->asset === $base) {
                    $baseLedgerAmount += $entry->amount;
                }
            }
            $expectedBaseSign = $side === 'buy' ? 1 : -1;
            if ($baseLedgerAmount !== 0.0 && $baseLedgerAmount * $expectedBaseSign <= 0) {
                return $reject(__('sens de l’écriture crypto incompatible avec l’exécution', __FILE__), $trade);
            }
            if ($baseLedgerAmount !== 0.0
                && abs(abs($baseLedgerAmount) - (float) $volume) > max(1e-8, (float) $volume * 1e-6)) {
                return $reject(__('quantité crypto du registre différente du volume exécuté', __FILE__), $trade);
            }
            $virtual = $baseLedgerAmount === 0.0;

            $refid = 'margin-fill-' . $id;
            $quoteEntry = (object) [
                'time' => (string) $time, 'refid' => $refid, 'type' => 'trade', 'subtype' => 'tradespot',
                'aclass' => 'currency', 'asset' => $quote, 'amount' => ($side === 'buy' ? '-' : '') . (string) $cost,
                'balance' => '0', 'fee' => (string) $fee,
            ];
            $baseEntry = (object) [
                'time' => (string) $time, 'refid' => $refid, 'type' => 'trade', 'subtype' => 'tradespot',
                'aclass' => 'currency', 'asset' => $base, 'amount' => ($side === 'buy' ? '' : '-') . (string) $volume,
                'balance' => '0', 'fee' => '0',
            ];
            foreach ([$quoteEntry, $baseEntry] as $entry) {
                $entry->_marginSynthetic = true;
                $entry->_marginVirtual = $virtual;
                $entry->_marginBaseAsset = $base;
                $entry->_marginVolume = (float) $volume;
                $entry->_marginSide = $side;
                $entry->_marginTradeId = $id;
            }
            $events[$id] = [$quoteEntry, $baseEntry];
        }

        foreach ($marginLedgerIds as $id => $_) {
            if (!isset($covered[$id])) {
                if ($onDiagnostic !== null) {
                    $matched = count(array_intersect_key($marginLedgerIds, $covered));
                    $onDiagnostic(sprintf(
                        __('Bilan fiscal : rapprochement marge — écritures de marge liées : %d sur %d ; première écriture non liée le %s UTC.', __FILE__),
                        $matched, count($marginLedgerIds), gmdate('d/m/Y H:i:s', (int) $ledger[$id]->time)
                    ));
                }
                return $reject(__('au moins une écriture de marge n’est liée à aucune exécution ; rapprochement global non validé', __FILE__));
            }
        }
        if ($onDiagnostic !== null) {
            $onDiagnostic(sprintf(
                __('Bilan fiscal : rapprochement marge validé — %d exécutions ; %d écritures de marge liées.', __FILE__),
                count($events), count($marginLedgerIds)
            ));
        }
        return [$events, $covered, null, []];
    }

    private static function isClosingTrade(stdClass $trade): bool
    {
        return is_string($trade->misc ?? null) && in_array('closing', explode(',', $trade->misc), true);
    }

    private static function tradeProblemMovements(stdClass $trade, array $pairs): array
    {
        $pair = $trade->pair ?? null;
        $assets = is_string($pair) ? ($pairs[$pair] ?? []) : [];
        $decimal = static function ($value): ?string {
            return self::isDecimal($value, true) ? $value : null;
        };
        return [
            ['asset' => isset($assets['base']) ? self::diagnosticCode($assets['base']) : __('actif de base', __FILE__),
                'amount' => $decimal($trade->vol ?? null), 'fee' => null],
            ['asset' => isset($assets['quote']) ? self::diagnosticCode($assets['quote']) : __('devise de cotation', __FILE__),
                'amount' => $decimal($trade->cost ?? null), 'fee' => $decimal($trade->fee ?? null)],
        ];
    }

    private static function tradeIndicators(stdClass $trade): string
    {
        $margin = $trade->margin ?? null;
        $marginState = !is_numeric($margin) ? __('absent ou invalide', __FILE__)
            : ((float) $margin > 0 ? __('positif', __FILE__) : __('nul', __FILE__));
        $positionStatus = in_array($trade->posstatus ?? null, ['open', 'closed'], true)
            ? $trade->posstatus : __('absent', __FILE__);
        $linked = $trade->ledgers ?? null;
        $ledgerState = is_array($linked) ? 'tableau (' . count($linked) . ')' : gettype($linked);
        return sprintf(
            __('margin=%s, posstatus=%s, postxid=%s, closing=%s, ledgers=%s', __FILE__),
            $marginState,
            $positionStatus,
            is_string($trade->postxid ?? null) && $trade->postxid !== '' ? __('présent', __FILE__) : __('absent', __FILE__),
            self::isClosingTrade($trade) ? __('présent', __FILE__) : __('absent', __FILE__),
            $ledgerState
        );
    }

    private static function diagnosticCode($value): string
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9._\/-]{0,64}\z/', $value)
            ? $value : __('code absent ou invalide', __FILE__);
    }

    private static function validate($entry): stdClass
    {
        if (!$entry instanceof stdClass || !is_string($entry->refid ?? null) || $entry->refid === ''
            || !is_numeric($entry->time ?? null) || !is_finite((float) $entry->time) || $entry->time < 0
            || !is_string($entry->type ?? null) || !is_string($entry->subtype ?? null) || !is_string($entry->aclass ?? null)
            || !is_string($entry->asset ?? null) || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,31}\z/', $entry->asset)) {
            throw new RuntimeException(__('Une écriture du registre Kraken est invalide.', __FILE__));
        }

        $normalized = clone $entry;
        foreach (['amount', 'fee', 'balance'] as $field) {
            if (!self::isDecimal($entry->$field ?? null, true)) {
                throw new RuntimeException(__('Un montant du registre Kraken est invalide.', __FILE__));
            }
            $normalized->$field = (float) $entry->$field;
        }
        $normalized->_reportedAmounts = ['amount' => $entry->amount, 'fee' => $entry->fee];
        $normalized->_reportedBalance = $entry->balance;
        return $normalized;
    }

    private static function isDecimal($value, bool $signed = false): bool
    {
        return is_string($value) && preg_match('/\A' . ($signed ? '-?' : '') . '[0-9]+(?:\.[0-9]+)?\z/', $value) === 1
            && is_finite((float) $value);
    }

    private static function isEuro(stdClass $entry): bool
    {
        return $entry->aclass === 'currency' && in_array($entry->asset, ['ZEUR', 'EUR'], true);
    }

    private static function isEuroMarginSettlement(array $group): bool
    {
        if (count($group) !== 2) {
            return false;
        }
        [$out, $in] = $group[0]->amount < 0 ? $group : array_reverse($group);
        return $out->type === 'settled' && $in->type === 'settled' && $out->time === $in->time
            && self::isEuro($out) && $out->amount < 0 && $in->amount > 0 && $in->aclass === 'currency'
            && !self::isFiatAsset(Market::underlyingAsset($in->asset)) && $out->fee === 0.0 && $in->fee === 0.0;
    }

    private static function exchange(array $group, string &$rejection): ?array
    {
        if (count($group) !== 2) {
            $rejection = in_array($group[0]->type, self::EXCHANGE_TYPES, true)
                ? __('deux écritures attendues pour un échange', __FILE__)
                : __('type d’opération hors périmètre', __FILE__);
            return null;
        }
        [$out, $in] = $group[0]->amount < 0 ? $group : array_reverse($group);
        if ($out->asset === $in->asset || (self::isEuro($out) && self::isEuro($in))) {
            $rejection = __('même actif des deux côtés de l’échange', __FILE__);
            return null;
        }
        if ($out->amount >= 0 || $in->amount <= 0) {
            $rejection = __('un débit et un crédit non nuls sont attendus', __FILE__);
            return null;
        }
        if ($out->fee < 0 || $in->fee < 0) {
            $rejection = __('frais négatifs', __FILE__);
            return null;
        }
        if (!in_array([$out->type, $in->type], [['trade', 'trade'], ['spend', 'receive']], true)) {
            $rejection = __('types d’écritures incompatibles', __FILE__);
            return null;
        }
        foreach ([$out, $in] as $entry) {
            if ($entry->aclass !== 'currency') {
                $rejection = __('classe d’actif non prise en charge', __FILE__);
                return null;
            }
            if (!in_array($entry->subtype, ['', 'spot', 'tradespot'], true)) {
                $rejection = __('sous-type d’échange non pris en charge', __FILE__);
                return null;
            }
            if (!self::isEuro($entry) && in_array(ltrim($entry->asset, 'Z'), self::OTHER_FIAT, true)) {
                $rejection = __('devise fiat autre que l’euro', __FILE__);
                return null;
            }
        }
        if (!self::isEuro($in) && $in->fee >= $in->amount) {
            $rejection = __('quantité crypto nette reçue non positive', __FILE__);
            return null;
        }
        return [$out, $in];
    }

    private static function describeUnsupportedOperation(DateTimeImmutable $date, string $rejection, array $group): string
    {
        $details = [];
        $signs = [-1 => '-', 0 => '0', 1 => '+'];
        foreach (array_slice($group, 0, 5) as $entry) {
            $details[] = sprintf(
                __('type="%s", subtype="%s", aclass="%s", asset="%s", signe du montant=%s, signe des frais=%s', __FILE__),
                self::diagnosticCode($entry->type),
                self::diagnosticCode($entry->subtype),
                self::diagnosticCode($entry->aclass),
                $entry->asset,
                $signs[$entry->amount <=> 0.0],
                $signs[$entry->fee <=> 0.0]
            );
        }
        if (count($group) > count($details)) {
            $details[] = '…';
        }
        $utc = gmdate('d/m/Y H:i:s', $date->getTimestamp());
        if (count($group) === 1 && $group[0]->type === 'transfer') {
            [$seconds, $fraction] = explode('.', sprintf('%.6F', (float) $group[0]->time), 2);
            $fraction = rtrim($fraction, '0');
            $utc = gmdate('d/m/Y H:i:s', (int) $seconds) . ($fraction === '' ? '' : '.' . $fraction);
        }
        return sprintf(
            __('Bilan fiscal : opération non prise en charge le %s UTC — %s (%d écriture(s)) : %s.', __FILE__),
            $utc,
            $rejection,
            count($group),
            implode(' ; ', $details)
        );
    }

    private static function portfolioComposition(array $balances): array
    {
        $composition = [];
        foreach ($balances as $asset => $balance) {
            $asset = Market::underlyingAsset((string) $asset);
            if ($balance > 0 && !self::isFiatAsset($asset)) {
                $composition[$asset] = ($composition[$asset] ?? 0.0) + $balance;
            }
        }
        ksort($composition, SORT_STRING);
        return $composition;
    }

    private static function portfolioValue(array $balances, float $time, callable $quote, array $executionRates = [], ?array &$missing = null): ?float
    {
        $value = 0.0;
        $priced = false;
        foreach ($balances as $asset => $balance) {
            if ($balance <= 0 || in_array($asset, ['EUR', 'ZEUR'], true)
                || in_array(ltrim((string) $asset, 'Z'), self::OTHER_FIAT, true)) {
                continue;
            }
            $rate = $executionRates[$asset] ?? $quote((string) $asset, $time);
            if ($rate === null || !is_finite($rate) || $rate <= 0) {
                if ($missing === null) {
                    return null;
                }
                $missing[] = (string) $asset;
                continue;
            }
            $priced = true;
            $value += $balance * $rate;
        }
        return is_finite($value) && ($priced || !$missing) ? $value : null;
    }
}
