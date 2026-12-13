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
    if (in_array($action, ['startAnnualTaxReport', 'getAnnualTaxReportStatus',
        'getSavedAnnualTaxReport', 'startAnnualTaxReportForEquipment'], true)) {
        if (config::byKey('displayDesktopPanel', 'kraken', 0) == 0) {
            throw new RuntimeException(__('Le panneau Kraken n’est pas activé.', __FILE__), 401);
        }
        if ($action === 'startAnnualTaxReport') {
            $result = kraken::startAnnualTaxReportJob(init('walletId'), init('exclusive') === '1');
        } elseif ($action === 'startAnnualTaxReportForEquipment') {
            $result = kraken::startTaxReportEquipmentJob(init('equipmentId'));
        } elseif ($action === 'getSavedAnnualTaxReport') {
            $result = kraken::getSavedTaxReport(init('equipmentId'));
        } else {
            $result = kraken::getAnnualTaxReportJob(init('walletId'), init('jobId'), init('exclusive') === '1');
        }
        ajax::success($result);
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
    if (in_array($action ?? null, ['startAnnualTaxReport', 'getAnnualTaxReportStatus',
        'getSavedAnnualTaxReport', 'startAnnualTaxReportForEquipment'], true)) {
        log::add('kraken', 'debug', __('Bilan fiscal : demande de lancement ou de suivi rejetée. ', __FILE__) . $e->getMessage());
    }
    ajax::error(displayException($e), $e->getCode());
}
