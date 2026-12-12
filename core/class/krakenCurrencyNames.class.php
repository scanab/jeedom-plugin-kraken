<?php

namespace Jeedom\Kraken;

use log;
use RuntimeException;

require_once __DIR__ . '/krakenApi.class.php';

final class CurrencyNames
{
    private const GROUPS = ['Digital Currency Funding', 'Payment Methods', 'kAssets'];

    public static function describe(array $symbols): array
    {
        try {
            $names = self::namesFromComponents(Api::getStatusComponents());
            if ($names === []) {
                throw new RuntimeException(__('Kraken n’a fourni aucun libellé d’actif exploitable.', __FILE__));
            }
        } catch (RuntimeException $e) {
            log::add('kraken', 'warning', $e->getMessage());
            return ['symbols' => $symbols, 'names' => null];
        }
        return ['symbols' => $symbols, 'names' => (object) $names];
    }

    private static function namesFromComponents(array $components): array
    {
        $groups = [];
        foreach ($components as $component) {
            if (($component->group ?? false) === true && is_string($component->id ?? null)
                && in_array($component->name ?? null, self::GROUPS, true)) {
                $groups[$component->id] = true;
            }
        }
        $names = [];
        foreach ($components as $component) {
            if (!is_string($component->group_id ?? null) || !isset($groups[$component->group_id])
                || !is_string($component->name ?? null)
                || !preg_match('/\A(.+?)\s+\(([A-Za-z0-9._-]{1,32})\)(?:\s+(?:[-–—]|\().*)?\z/u', $component->name, $match)) {
                continue;
            }
            $name = trim($match[1]);
            if ($name === '' || strlen($name) > 128 || preg_match('/[<>{}\x00-\x1f\x7f]/', $name)) {
                continue;
            }
            $code = $match[2];
            // Several funding networks can list the same symbol under different names.
            $names[$code] = ($names[$code] ?? $name) === $name ? $name : false;
        }
        return array_filter($names, 'is_string');
    }
}
