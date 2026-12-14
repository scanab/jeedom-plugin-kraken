<?php
if (!isConnect()) {
    throw new Exception('{{401 - Accès non autorisé}}');
}
if (config::byKey('displayDesktopPanel', 'kraken', 0) == 0) {
    echo '<p class="alert alert-info">{{Activez le panneau desktop dans la configuration du plugin Kraken.}}</p>';
    return;
}

$equipments = [];
$valuations = [];
foreach (kraken::byType('kraken', true) as $equipment) {
    if (!$equipment->hasRight('r')) {
        continue;
    }
    $equipments[$equipment->getId()] = $equipment;
    if ($equipment->isValuation()) {
        $valuations[$equipment->getId()] = $equipment;
    }
}
if ($valuations === []) {
    echo '<p class="alert alert-info">{{Aucune valorisation Kraken active et accessible.}}</p>';
    return;
}

$valuationId = filter_var(init('valuation', array_key_first($valuations)), FILTER_VALIDATE_INT);
$valuation = $valuations[$valuationId] ?? null;
if ($valuation === null) {
    throw new RuntimeException(__('Cette valorisation Kraken est indisponible.', __FILE__));
}
$wallet = $equipments[filter_var($valuation->getConfiguration('walletId'), FILTER_VALIDATE_INT)] ?? null;
if ($wallet !== null && !$wallet->isWallet()) {
    $wallet = null;
}
$allocations = array_filter($equipments, static function (kraken $equipment) use ($valuationId): bool {
    return $equipment->isAllocation()
        && filter_var($equipment->getConfiguration('valuationId'), FILTER_VALIDATE_INT) === $valuationId;
});
$allocationId = init('allocation', array_key_first($allocations));
$allocation = $allocations[filter_var($allocationId, FILTER_VALIDATE_INT)] ?? null;
if ($allocationId !== null && $allocation === null) {
    throw new RuntimeException(__('Cette répartition Kraken est indisponible pour la valorisation choisie.', __FILE__));
}

$historyCommands = static function (?kraken $equipment, string $logicalId, bool $isPrefix = true): array {
    $commands = [];
    if ($equipment === null) {
        return $commands;
    }
    foreach ($equipment->getCmd('info') as $cmd) {
        $id = $cmd->getLogicalId();
        if (($isPrefix ? strpos($id, $logicalId) === 0 : $id === $logicalId)
            && $cmd->getSubType() === 'numeric' && $cmd->getIsVisible() && $cmd->getIsHistorized() == 1) {
            $commands[(int) $cmd->getId()] = $cmd;
        }
    }
    uasort($commands, static function (cmd $left, cmd $right): int {
        $leftValue = $left->getCache('value');
        $rightValue = $right->getCache('value');
        $comparison = is_numeric($rightValue) <=> is_numeric($leftValue);
        if ($comparison === 0 && is_numeric($leftValue)) {
            $comparison = (float) $rightValue <=> (float) $leftValue;
        }
        return $comparison ?: strnatcasecmp($left->getName(), $right->getName());
    });
    return $commands;
};
$values = $historyCommands($valuation, kraken::VALUE_PREFIX);
$shares = $historyCommands($allocation, kraken::ALLOCATION_PREFIX);
$charts = [
    'total' => ['{{Historique de la valeur totale}}', $historyCommands($valuation, kraken::VALUATION_TOTAL, false)],
    'values' => ['{{Historique de la valeur par actif — aires empilées}}', $values],
    'shares' => ['{{Évolution des parts (%) par actif — aires empilées}}', $shares],
    'values-individual' => ['{{Historique de la valeur par actif}}', $values],
    'shares-individual' => ['{{Évolution des parts (%) par actif}}', $shares],
    'balances' => ['{{Historique des soldes par actif}}', $historyCommands($wallet, kraken::BALANCE_PREFIX)],
];
$noAllocation = '{{Aucune répartition active et accessible n’est liée à cette valorisation.}}';
$escape = static function (string $text): string {
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
};
?>

<div id="krakenPanel" class="container-fluid"
     data-loading="{{Chargement de l’historique…}}"
     data-no-data="{{Aucune donnée sur la période choisie dans Jeedom.}}"
     data-error="{{Impossible de charger cet historique.}}"
     data-no-charts="{{Graphiques indisponibles : Highcharts est introuvable.}}">
    <h2>{{Portefeuille Kraken}}</h2>
    <div class="form-inline">
        <label for="krakenPanelValuation">{{Valorisation}}</label>
        <select id="krakenPanelValuation" class="form-control">
            <?php foreach ($valuations as $id => $equipment) { ?>
                <option value="<?= (int) $id ?>" <?= $id === $valuationId ? 'selected' : '' ?>><?= $escape($equipment->getHumanName()) ?></option>
            <?php } ?>
        </select>
        <?php if (count($allocations) > 1) { ?>
            <label for="krakenPanelAllocationSelect">{{Répartition}}</label>
            <select id="krakenPanelAllocationSelect" class="form-control">
                <?php foreach ($allocations as $id => $equipment) { ?>
                    <option value="<?= (int) $id ?>" <?= $id === (int) $allocationId ? 'selected' : '' ?>><?= $escape($equipment->getHumanName()) ?></option>
                <?php } ?>
            </select>
        <?php } ?>
    </div>
    <p class="help-block">{{Les courbes utilisent la période d’affichage de l’historique configurée dans Jeedom.}}</p>

    <div class="row" style="display: flex; flex-wrap: wrap;">
        <section class="col-xs-12 col-md-6">
            <h3>{{Répartition actuelle}}</h3>
            <div id="krakenPanelAllocation" class="panel panel-default" style="height: 280px;">
                <?php if ($allocation === null) { ?>
                    <p class="panel-body"><?= $noAllocation ?></p>
                <?php } else {
                    echo $allocation->renderAllocationPie('#krakenPanelAllocation .kraken-allocation-chart');
                } ?>
            </div>
        </section>
        <?php foreach ($charts as $key => [$title, $commands]) {
            $stacked = in_array($key, ['values', 'shares'], true);
            ?>
            <section class="col-xs-12 col-md-6" data-history="<?= $key ?>" <?= $stacked ? 'data-history-stacked' : '' ?> aria-labelledby="kraken-panel-<?= $key ?>">
                <h3 id="kraken-panel-<?= $key ?>"><?= $title ?></h3>
                <div class="panel panel-default">
                    <div class="panel-body">
                        <?php if ($commands === []) { ?>
                            <?php if (in_array($key, ['shares', 'shares-individual'], true) && $allocation === null) { ?>
                                <p><?= $noAllocation ?></p>
                            <?php } elseif ($key === 'balances' && $wallet === null) { ?>
                                <p>{{Le portefeuille source est indisponible.}}</p>
                            <?php } else { ?>
                                <p>{{Aucune commande visible et historisée pour ce graphique.}}</p>
                            <?php } ?>
                        <?php } else { ?>
                            <?php if ($stacked || $key === 'total') { ?>
                                <?php foreach ($commands as $id => $cmd) { ?>
                                    <input type="hidden" value="<?= $id ?>" data-history-command>
                                <?php } ?>
                            <?php } else { ?>
                                <label for="kraken-panel-<?= $key ?>-asset">{{Actif}}</label>
                                <select id="kraken-panel-<?= $key ?>-asset" class="form-control input-sm" data-history-command>
                                    <?php foreach ($commands as $id => $cmd) {
                                        $value = $cmd->getCache('value');
                                        $label = is_numeric($value)
                                            ? trim($value . ' ' . $cmd->getUnite())
                                            : __('Valeur indisponible', __FILE__);
                                        ?>
                                        <option value="<?= $id ?>"><?= $escape($cmd->getName() . ' (' . $label . ')') ?></option>
                                    <?php } ?>
                                </select>
                            <?php } ?>
                            <p data-history-status role="status"></p>
                            <div data-history-chart style="height: <?= $stacked ? 480 : 240 ?>px;" hidden></div>
                        <?php } ?>
                    </div>
                </div>
            </section>
        <?php } ?>
    </div>
</div>
<?php
include_file('desktop/common', 'ui', 'js');
include_file('desktop', 'krakenPanel', 'js', 'kraken');
?>
