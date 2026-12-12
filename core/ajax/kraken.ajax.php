<?php

try {
    require_once __DIR__ . '/../../../../core/php/core.inc.php';
    include_file('core', 'authentification', 'php');

    if (!isConnect('admin')) {
        throw new RuntimeException(__('401 - Accès non autorisé', __FILE__), 401);
    }
    ajax::init();

    if (init('action') === 'getQuoteCurrencies') {
        ajax::success(kraken::getQuoteCurrencies(init('walletId')));
    }
    if (init('action') === 'getMarketCurrencies') {
        ajax::success(kraken::getMarketCurrencies(init('currency')));
    }
    throw new RuntimeException(__('Action Kraken inconnue.', __FILE__));
} catch (Exception $e) {
    ajax::error(displayException($e), $e->getCode());
}
