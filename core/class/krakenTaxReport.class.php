<?php

namespace Jeedom\Kraken;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use stdClass;

final class TaxReport
{
    private const FIRST_TAX_YEAR = 2019;
    private const EXCHANGE_TYPES = ['trade', 'spend', 'receive'];
    private const OTHER_FIAT = ['AED', 'ARS', 'AUD', 'BRL', 'CAD', 'CHF', 'CNY', 'GBP', 'HKD', 'INR',
        'JPY', 'KRW', 'MXN', 'NZD', 'PLN', 'SGD', 'TRY', 'USD', 'ZAR'];

    /**
     * @param callable(string, float): ?float $quote
     * @param (callable(string): void)|null $onDiagnostic
     */
    public static function summarize(array $ledger, DateTimeImmutable $asOf, bool $exclusive, callable $quote, ?callable $onDiagnostic = null): array
    {
        $paris = new DateTimeZone('Europe/Paris');
        $asOf = $asOf->setTimezone($paris);
        $cutoff = (float) $asOf->format('U.u');
        $currentYear = (int) $asOf->format('Y');
        $firstYear = $currentYear;
        $groups = [];
        foreach (array_reverse($ledger) as $entry) {
            $entry = self::validate($entry);
            if ($entry->time > $cutoff) {
                continue;
            }
            $exchange = in_array($entry->type, self::EXCHANGE_TYPES, true);
            if ($exchange) {
                $groups['trade:' . $entry->refid][] = $entry;
            } else {
                $groups[] = [$entry];
            }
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
        $basis = 0.0;
        $openingCosts = [];
        $openingBasisReason = null;
        $historyProblem = null;
        $balanceProblem = null;
        $basisProblem = null;
        $snapshots = [];
        $rows = [];
        $cryptoTransfers = [];
        foreach (range($firstYear, $currentYear) as $year) {
            $fiscalYear = $year >= self::FIRST_TAX_YEAR;
            if ($year === self::FIRST_TAX_YEAR) {
                foreach ($openingCosts as $asset => $cost) {
                    if ($cost['total'] === null) {
                        $basisProblem = $basisProblem ?? sprintf(
                            __('Vente partielle avant 2019 : coût des unités restantes indéterminé (%s)', __FILE__),
                            $asset
                        );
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
            $recovered = $gain = 0.0;
            foreach ($byYear[$year] ?? [] as [$date, $group]) {
                $time = (float) $group[0]->time;
                $after = $balances;
                foreach ($group as $entry) {
                    $before = ($after[$entry->asset] ?? 0.0) + $entry->amount - $entry->fee;
                    if ($entry->balance < 0 || abs($before - $entry->balance) > max(1e-10, abs($entry->balance) * 1e-14)) {
                        $balanceProblem = $balanceProblem ?? __('Soldes du registre non réconciliés', __FILE__) . ' (' . $entry->asset . ', ' . $date->format('d/m/Y') . ')';
                        $historyProblem = $historyProblem ?? $balanceProblem;
                    }
                    $after[$entry->asset] = $entry->balance;
                }

                $first = $group[0];
                if ($first->aclass === 'currency' && !self::isEuro($first)
                    && !in_array(ltrim($first->asset, 'Z'), self::OTHER_FIAT, true)
                    && (($first->type === 'deposit' && $first->amount > 0) || ($first->type === 'withdrawal' && $first->amount < 0))) {
                    $cryptoTransfers[] = ['date' => $date->format('d/m/Y H:i:s'), 'type' => $first->type,
                        'asset' => $first->asset, 'amount' => abs($first->amount), 'fee' => $first->fee];
                }
                $rejection = '';
                if (count($group) === 1 && self::isEuro($first) && in_array($first->type, ['deposit', 'withdrawal'], true)) {
                    if ($first->type === 'deposit' && $first->amount > 0) {
                        $row['deposits'] += $first->amount;
                    } elseif ($first->type === 'withdrawal' && $first->amount < 0) {
                        $row['withdrawals'] -= $first->amount;
                    } else {
                        $historyProblem = $historyProblem ?? __('Mouvement EUR non reconnu', __FILE__) . ' (' . $date->format('d/m/Y') . ')';
                    }
                } elseif (($exchange = self::exchange($group, $rejection)) !== null) {
                    [$out, $in] = $exchange;
                    if (self::isEuro($out)) {
                        $cost = -$out->amount + $out->fee;
                        $row['purchases'] += $cost;
                        if ($fiscalYear) {
                            $basis += $cost;
                        } else {
                            $unitCost = $cost / $in->amount;
                            $previous = $openingCosts[$in->asset] ?? ['total' => 0.0, 'unit' => $unitCost];
                            $openingCosts[$in->asset] = [
                                'total' => $previous['total'] === null ? null : $previous['total'] + $cost,
                                'unit' => $previous['unit'] === $unitCost ? $unitCost : null,
                            ];
                        }
                    } elseif (self::isEuro($in)) {
                        $price = $in->amount / -$out->amount;
                        $fee = $in->fee + $out->fee * $price;
                        $row['proceeds'] += $in->amount - $fee;
                        $row['fees'] += $fee;
                        if (!$fiscalYear) {
                            if ($out->balance === 0.0) {
                                unset($openingCosts[$out->asset]);
                            } elseif (isset($openingCosts[$out->asset])) {
                                $remaining = &$openingCosts[$out->asset];
                                $remaining['total'] = $remaining['unit'] === null ? null : $remaining['unit'] * $out->balance;
                                unset($remaining);
                            }
                            $balances = $after;
                            continue;
                        }
                        $sale = ['date' => $date->format('d/m/Y H:i:s'), 'asset' => $out->asset, 'gross' => $in->amount,
                            'fee' => $fee, 'net' => $in->amount - $fee, 'portfolio' => null, 'basis' => null,
                            'recovered' => null, 'gain' => null];
                        if ($exclusive && $historyProblem === null && $basisProblem === null) {
                            $value = self::portfolioValue($balances, $time, $quote, [$out->asset => $price]);
                            if ($value === null || $value < $in->amount - 1e-8 || $value <= 0 || $fee > $in->amount) {
                                $basisProblem = __('Valorisation EUR ou montant de cession indisponible ou incohérent', __FILE__) . ' (' . $sale['date'] . ')';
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
                    } elseif (!$fiscalYear) {
                        $basisProblem = $basisProblem ?? __('Capital au 01/01/2019 à reconstituer : échange crypto-crypto antérieur', __FILE__) . ' (' . $date->format('d/m/Y') . ')';
                    }
                } elseif ($historyProblem === null) {
                    $historyProblem = __('Opération non prise en charge', __FILE__) . ' (' . $first->type . ', ' . $date->format('d/m/Y') . ')';
                    if ($onDiagnostic !== null) {
                        $onDiagnostic(self::describeUnsupportedOperation($date, $rejection, $group));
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
            if ($balanceProblem === null) {
                $snapshots[$year] = $balances;
            } else {
                $row['valueReason'] = $balanceProblem;
            }
            $rows[$year] = $row;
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
        return ['asOf' => $asOf->format('d/m/Y H:i:s'), 'years' => array_values(array_reverse($rows, true)),
            'openingBasisReason' => $openingBasisReason,
            'cryptoTransfers' => array_reverse($cryptoTransfers)];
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
            if (!is_string($entry->$field ?? null) || !preg_match('/\A-?[0-9]+(?:\.[0-9]+)?\z/', $entry->$field)
                || !is_finite((float) $entry->$field)) {
                throw new RuntimeException(__('Un montant du registre Kraken est invalide.', __FILE__));
            }
            $normalized->$field = (float) $entry->$field;
        }
        return $normalized;
    }

    private static function isEuro(stdClass $entry): bool
    {
        return $entry->aclass === 'currency' && in_array($entry->asset, ['ZEUR', 'EUR'], true);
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
        if (self::isEuro($out) && $in->fee > 0) {
            $rejection = __('frais prélevés sur la crypto achetée en euros', __FILE__);
            return null;
        }
        if (!self::isEuro($out) && !self::isEuro($in) && ($out->fee > 0 || $in->fee > 0)) {
            $rejection = __('frais sur un échange crypto-crypto', __FILE__);
            return null;
        }
        return [$out, $in];
    }

    private static function describeUnsupportedOperation(DateTimeImmutable $date, string $rejection, array $group): string
    {
        $details = [];
        $signs = [-1 => '-', 0 => '0', 1 => '+'];
        $code = static function (string $value): string {
            return preg_match('/\A[A-Za-z0-9._-]{0,32}\z/', $value) ? $value : __('code invalide', __FILE__);
        };
        foreach (array_slice($group, 0, 5) as $entry) {
            $details[] = sprintf(
                __('type="%s", subtype="%s", aclass="%s", asset="%s", signe du montant=%s, signe des frais=%s', __FILE__),
                $code($entry->type),
                $code($entry->subtype),
                $code($entry->aclass),
                $entry->asset,
                $signs[$entry->amount <=> 0.0],
                $signs[$entry->fee <=> 0.0]
            );
        }
        if (count($group) > count($details)) {
            $details[] = '…';
        }
        return sprintf(
            __('Bilan fiscal : opération non prise en charge le %s UTC — %s (%d écriture(s)) : %s.', __FILE__),
            gmdate('d/m/Y H:i:s', $date->getTimestamp()),
            $rejection,
            count($group),
            implode(' ; ', $details)
        );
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
