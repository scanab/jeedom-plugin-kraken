<?php

use Jeedom\Kraken\CurrencyNames;

try {
    require_once __DIR__ . '/../../../../core/php/core.inc.php';
    include_file('core', 'authentification', 'php');

    if (!isConnect('admin')) {
        throw new RuntimeException(__('401 - Accès non autorisé', __FILE__), 401);
    }
    ajax::init();

    $action = init('action');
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
    ajax::error(displayException($e), $e->getCode());
}
