<?php

use Jeedom\Kraken\CurrencyNames;

try {
    require_once __DIR__ . '/../../../../core/php/core.inc.php';
    include_file('core', 'authentification', 'php');

    if (!isConnect()) {
        throw new RuntimeException(__('401 - Accès non autorisé', __FILE__), 401);
    }
    ajax::init();

    $action = init('action');
    if ($action === 'getAnnualTaxReport') {
        if (config::byKey('displayDesktopPanel', 'kraken', 0) == 0) {
            throw new RuntimeException(__('Le panneau Kraken n’est pas activé.', __FILE__), 401);
        }
        set_time_limit(180);
        ajax::success(kraken::getAnnualTaxReport(init('walletId'), init('exclusive') === '1'));
    }
    if (!isConnect('admin')) {
        throw new RuntimeException(__('401 - Accès non autorisé', __FILE__), 401);
    }
    if ($action === 'getQuoteCurrencies') {
        $symbols = kraken::getQuoteCurrencies(init('walletId'));
    } elseif ($action === 'getMarketCurrencies') {
        $symbols = kraken::getMarketCurrencies(init('currency'));
    } else {
        throw new RuntimeException(__('Action Kraken inconnue.', __FILE__));
    }

    require_once __DIR__ . '/../class/krakenCurrencyNames.class.php';
    ajax::success(CurrencyNames::describe($symbols));
} catch (Exception $e) {
    if (($action ?? null) === 'getAnnualTaxReport') {
        log::add('kraken', 'debug', __('Bilan fiscal : calcul interrompu. Le motif est affiché dans le panneau.', __FILE__));
    }
    ajax::error(displayException($e), $e->getCode());
}
