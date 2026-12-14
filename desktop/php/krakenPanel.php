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
$wallets = [];
foreach (kraken::byType('kraken', true) as $equipment) {
    if (!$equipment->hasRight('r')) {
        continue;
    }
    $equipments[$equipment->getId()] = $equipment;
    if ($equipment->isValuation()) {
        $valuations[$equipment->getId()] = $equipment;
    }
    if ($equipment->isWallet()) {
        $wallets[$equipment->getId()] = $equipment;
    }
}
if ($valuations === [] && $wallets === []) {
    echo '<p class="alert alert-info">{{Aucune valorisation Kraken active et accessible.}}</p>';
    return;
}

$valuationId = filter_var(init('valuation', array_key_first($valuations)), FILTER_VALIDATE_INT);
$valuation = $valuations[$valuationId] ?? null;
if ($valuation === null && $valuations !== []) {
    throw new RuntimeException(__('Cette valorisation Kraken est indisponible.', __FILE__));
}
$wallet = $wallets[filter_var($valuation === null ? null : $valuation->getConfiguration('walletId'), FILTER_VALIDATE_INT)] ?? null;
$taxWallet = $wallet ?? ($wallets[array_key_first($wallets)] ?? null);
$taxWalletId = $taxWallet === null ? null : (int) $taxWallet->getId();
$taxReportEquipments = [];
foreach ($equipments as $equipment) {
    $sourceWalletId = filter_var($equipment->getConfiguration('taxWalletId'), FILTER_VALIDATE_INT);
    if ($equipment->isTaxReport() && $sourceWalletId !== false && isset($wallets[$sourceWalletId])) {
        $taxReportEquipments[$sourceWalletId][$equipment->getId()] = $equipment;
    }
}
$taxReportOptions = $taxWalletId === null ? [] : ($taxReportEquipments[$taxWalletId] ?? []);
$selectedTaxReportId = $taxReportOptions === [] ? null : (int) array_key_first($taxReportOptions);
$allocations = $valuation === null ? [] : array_filter($equipments, static function (kraken $equipment) use ($valuationId): bool {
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

<?php include_file('desktop', 'kraken', 'css', 'kraken'); ?>
<div id="krakenPanel" class="container-fluid"
     data-loading="{{Chargement de l’historique…}}"
     data-no-data="{{Aucune donnée sur la période choisie dans Jeedom.}}"
     data-error="{{Impossible de charger cet historique.}}"
     data-no-charts="{{Graphiques indisponibles : Highcharts est introuvable.}}">
    <h2>{{Portefeuille Kraken}}</h2>
    <ul class="nav nav-tabs nav-primary kraken-panel-tabs" role="tablist">
        <li role="presentation" class="active"><a href="#krakenPanelCharts" aria-controls="krakenPanelCharts" role="tab" data-toggle="tab"><i class="fas fa-chart-line" aria-hidden="true"></i><span> {{Graphiques}}</span></a></li>
        <li role="presentation"><a href="#krakenPanelTax" aria-controls="krakenPanelTax" role="tab" data-toggle="tab"><i class="far fa-file-alt" aria-hidden="true"></i><span> {{Fiscalité française}}</span></a></li>
    </ul>
    <div class="tab-content">
    <div id="krakenPanelCharts" class="tab-pane active" role="tabpanel">
    <?php if ($valuation === null) { ?>
        <p class="alert alert-info">{{Aucune valorisation Kraken active et accessible.}}</p>
    <?php } else { ?>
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
    <?php } ?>
    </div>

    <section id="krakenPanelTax" class="tab-pane" role="tabpanel"
             data-loading="{{Préparation du suivi du bilan fiscal…}}"
             data-saved-loading="{{Chargement du bilan enregistré…}}"
             data-saved="{{Bilan enregistré au}}"
             data-no-saved="{{Aucun bilan enregistré pour cet équipement. Lancez un recalcul explicite pour le créer.}}"
             data-queued="{{En attente du démarrage de la tâche Jeedom…}}"
             data-following="{{Calcul fiscal en arrière-plan : attente du résultat. Le suivi ne relance pas le calcul.}}"
             data-other-scope="{{Un calcul est en cours avec une autre confirmation du périmètre fiscal. Sélectionnez les mêmes paramètres pour le suivre.}}"
             data-as-of="{{Bilan calculé au}}"
             data-error="{{Impossible de calculer le bilan fiscal Kraken.}}"
             data-provisional="{{Provisoire}}"
             data-before-tax-regime="{{Régime antérieur non calculé}}"
             data-unavailable="{{Indisponible}}"
             data-partial-value="{{Sous-total estimé}}"
             data-missing-rates="{{Actifs sans cours EUR}}"
             data-chart-source="{{graphique historique Kraken, cours journalier}}"
             data-no-sales="{{Aucune vente en EUR repérée sur Kraken}}"
             data-opening-basis="{{Capital de départ au 01/01/2019 à reconstituer}}"
             data-incomplete="{{Données incomplètes}}"
             data-unconfirmed="{{Périmètre du foyer non confirmé}}"
             data-exempt="{{Exonération : détail des cessions au 2086}}"
             data-profit="{{Plus-value : 2086 → 3AN}}"
             data-loss="{{Moins-value : 2086 → 3BN}}"
             data-zero="{{Solde nul : détail des cessions au 2086}}">
        <h3>{{Bilan fiscal annuel — particuliers résidents fiscaux français}}</h3>
        <p class="alert alert-warning">{{Estimation à vérifier, pas une déclaration ni un calcul de l’impôt. Le régime prend en compte tout le portefeuille crypto du foyer fiscal, toutes plateformes et tous wallets confondus. Cet onglet ne lit que le compte Spot Kraken par défaut du portefeuille sélectionné.}}</p>
        <h4>{{Périodes d’application et sources officielles}}</h4>
        <ul>
            <li>{{Avant 2019 : les cessions pouvaient être imposables selon le régime applicable à l’époque. Le plugin affiche le suivi Kraken, pas une estimation de cet impôt.}}
                <a href="https://bofip.impots.gouv.fr/doctrine/pgp/11978-PGP">{{BOFiP — régime antérieur et changement en 2019}}</a></li>
            <li>{{Depuis le 1er janvier 2019 : régime de l’article 150 VH bis du CGI, issu de la loi de finances du 28 décembre 2018. Il repose sur la valeur du portefeuille global juste avant chaque cession.}}
                <a href="https://bofip.impots.gouv.fr/bofip/11968-PGP.html/identifiant%3DBOI-RPPM-PVBMC-30-20-20190902">{{BOFiP — méthode de calcul}}</a></li>
            <li>{{Depuis le 1er janvier 2023 : distinction entre gestion privée et activité professionnelle ; option pour le barème progressif pour les particuliers. Aucun taux d’imposition n’est appliqué ici.}}
                <a href="https://www.impots.gouv.fr/particulier/questions/comment-declarer-les-plus-ou-moins-values-sur-cessions-dactifs-numeriques">{{impots.gouv.fr — comment déclarer}}</a></li>
            <li>{{Pour les cessions à partir du 1er janvier 2026 : version issue de la loi du 25 juin 2026, centrée sur les crypto-actifs relevant de MiCA. Les NFT relèvent de règles distinctes et ne sont pas traités.}}
                <a href="https://www.legifrance.gouv.fr/codes/article_lc/LEGIARTI000054335309/2026-06-27">{{Légifrance — article 150 VH bis}}</a></li>
        </ul>
        <p>{{Le seuil de 305 € porte sur le total annuel des prix de cession retenus pour le foyer fiscal, pas sur les gains. Si les cessions sont exonérées, leurs prix restent à renseigner.}}
            <a href="https://www.impots.gouv.fr/formulaire/2086/declaration-des-plus-ou-moins-values-de-cessions-dactifs-numeriques">{{Formulaire 2086 et notice}}</a>.
            {{Un compte détenu auprès d’une entité étrangère se déclare séparément, même sans vente.}}
            <a href="https://www.impots.gouv.fr/formulaire/3916/declaration-par-un-resident-dun-compte-letranger-ou-dun-contrat-de-capitalisation-o">{{Formulaire 3916-bis}}</a>.</p>
        <p>{{Le calcul s’exécute en arrière-plan. Si un équipement de bilan persistant est associé au portefeuille sélectionné, le panneau charge son dernier rapport sans appeler Kraken. Le bouton le recalcule explicitement et met à jour cet équipement. Sans équipement sélectionné, le résultat reste temporaire dans le cache Jeedom pendant une heure. Au chargement, le panneau reprend aussi automatiquement un suivi compatible déjà en cours, sans lancer de calcul. En cas de perte de connexion, recliquez avec les mêmes paramètres pour reprendre le suivi. L’activation, la mise à jour et la désactivation du plugin arrêtent ses calculs fiscaux en cours.}}</p>
        <h4>{{Limites du calcul}}</h4>
        <ul>
            <li>{{Sont couverts les achats Spot payés en euros (frais d’achat compris), les ventes Spot contre euros, y compris les opérations instantanées à deux écritures appariées, et les échanges crypto-crypto sans soulte ni frais. Les opérations sur marge ne sont traitées que si leurs exécutions Spot sous-jacentes sont rapprochées sans ambiguïté ; les positions short, les paires non EUR et les historiques incomplets bloquent le calcul. Les dérivés, Earn et récompenses ne sont pas traités.}}</li>
            <li>{{Pour les cessions, le cours d’exécution valorise l’actif vendu. Pour les autres actifs, on utilise la dernière transaction publique Kraken sur une paire directe en EUR, au plus une minute avant la cession.}}</li>
            <li>{{Une opération non prise en charge ou une valorisation de cession manquante bloque le calcul fiscal de l’année et des suivantes. Les montants repérés dans le registre restent visibles mais peuvent être partiels. L’année en cours est provisoire.}}</li>
            <li>{{Le capital au 1er janvier 2019 ne retient que le coût des cryptos encore détenues. Les ventes contre euros sont traitées lorsque le coût restant est déterminable. Une vente partielle avec plusieurs coûts unitaires possibles ou un échange crypto-crypto avant 2019 peut empêcher cette reconstitution.}}</li>
            <li>{{Si Kraken limite les requêtes ou que le registre est trop volumineux pour être lu en entier dans le délai imparti, aucun bilan partiel n’est affiché.}}</li>
        </ul>
        <?php if ($wallets === []) { ?>
            <p class="alert alert-info">{{Aucun portefeuille Kraken actif et accessible.}}</p>
        <?php } else { ?>
            <form data-tax-form>
                <div class="form-inline">
                    <label for="krakenTaxWallet">{{Portefeuille Kraken}}</label>
                    <select id="krakenTaxWallet" class="form-control">
                        <?php foreach ($wallets as $id => $equipment) { ?>
                            <option value="<?= (int) $id ?>" <?= $taxWalletId !== null && $id === $taxWalletId ? 'selected' : '' ?>><?= $escape($equipment->getHumanName()) ?></option>
                        <?php } ?>
                    </select>
                    <label for="krakenTaxSavedEquipment">{{Équipement de bilan}}</label>
                    <select id="krakenTaxSavedEquipment" class="form-control">
                        <option value="" data-wallet-id="">{{Aucun — bilan temporaire}}</option>
                        <?php foreach ($taxReportEquipments as $sourceWalletId => $reports) { ?>
                            <?php foreach ($reports as $id => $equipment) { ?>
                                <option value="<?= (int) $id ?>" data-wallet-id="<?= (int) $sourceWalletId ?>"
                                    data-exclusive="<?= $equipment->getConfiguration('taxScopeConfirmed') == 1 ? '1' : '0' ?>"
                                    <?= (int) $id === $selectedTaxReportId ? 'selected' : '' ?>>
                                    <?= $escape($equipment->getHumanName()) ?>
                                </option>
                            <?php } ?>
                        <?php } ?>
                    </select>
                    <button class="btn btn-primary" type="submit" data-tax-calculate-temporary="{{Calculer le bilan annuel}}"
                        data-tax-recalculate-saved="{{Recalculer et enregistrer}}">{{Calculer le bilan annuel}}</button>
                </div>
                <div class="checkbox"><label>
                    <input type="checkbox" id="krakenTaxExclusive" <?= $selectedTaxReportId !== null
                        && $taxReportOptions[$selectedTaxReportId]->getConfiguration('taxScopeConfirmed') == 1 ? 'checked' : '' ?>
                        <?= $selectedTaxReportId !== null ? 'disabled' : '' ?>>
                    {{Pour les années calculées, ce compte couvre tous les avoirs et toutes les opérations crypto du foyer fiscal, y compris les acquisitions antérieures.}}
                </label></div>
                <p class="help-block">{{Si un équipement de bilan est sélectionné, le dernier rapport enregistré s’affiche sans appel à Kraken et le bouton lance un recalcul explicite qui remplace son rapport et ses historiques dédiés. Sans équipement, le bilan reste temporaire dans le cache. La clé du portefeuille doit autoriser « Interroger les écritures du registre » (Query ledger entries). Si le registre contient des opérations sur marge, elle doit aussi autoriser « Interroger les ordres et transactions clôturés » (Query closed orders & trades). Les appels à Kraken sont déclenchés uniquement par le bouton. Pour respecter les limites de l’API, la lecture complète peut prendre plusieurs minutes selon la taille de l’historique ; lancez un seul calcul à la fois.}}</p>
            </form>
            <div class="progress" data-tax-progress hidden>
                <div class="progress-bar progress-bar-striped active" role="progressbar"
                     aria-label="{{Calcul du bilan fiscal en cours}}" style="width: 100%"></div>
            </div>
            <p data-tax-status role="status"></p>
            <div data-tax-results hidden>
                <h4>{{Cessions et estimation fiscale depuis 2019 (EUR)}}</h4>
                <p class="alert alert-warning" data-tax-opening-basis hidden></p>
                <p class="alert alert-info" data-tax-margin hidden>{{Les exécutions Spot sur marge rapprochées sont traitées comme achats et ventes sous-jacents ; le P/L net du registre n’est pas utilisé. Les frais de financement et de rollover ne sont pas inclus. Vérifiez ce relevé indicatif.}}</p>
                <div class="table-responsive"><table class="table table-condensed table-striped">
                    <thead><tr><th>{{Année}}</th><th>{{Cessions nettes repérées}}</th><th>{{Frais de cession}}</th><th>{{Capital récupéré}}</th><th>{{Gain / perte net}}</th><th>{{Indication déclarative à vérifier}}</th></tr></thead>
                    <tbody data-tax-years></tbody>
                </table></div>
                <section data-tax-staking-rewards hidden>
                    <h4>{{Récompenses de staking et Earn par année}}</h4>
                    <p class="help-block">{{Quantités hors frais, cumulées par crypto et par année civile (heure de Paris). Kraken ne distingue pas toujours le staking des autres récompenses Earn dans son registre. Les transferts ne sont pas inclus. Ce relevé n’est pas une valorisation en euros et ne lève aucun blocage fiscal.}}</p>
                    <p data-tax-staking-rewards-empty hidden>{{Aucune récompense crypto de staking ou Earn repérée dans le registre lu.}}</p>
                    <div class="table-responsive" data-tax-staking-rewards-table hidden><table class="table table-condensed table-striped">
                        <thead><tr><th>{{Année}}</th><th>{{Crypto}}</th><th>{{Nombre de crédits}}</th><th>{{Quantité totale hors frais}}</th></tr></thead>
                        <tbody data-tax-staking-rewards-rows></tbody>
                    </table></div>
                </section>
                <section data-tax-airdrops hidden>
                    <h4>{{Airdrops par année}}</h4>
                    <p class="help-block">{{Quantités créditées hors frais, par crypto et par année civile (heure de Paris). Les crédits sont inclus dans le suivi du portefeuille. Leur coût d’acquisition fiscal reste à vérifier.}}</p>
                    <p data-tax-airdrops-empty hidden>{{Aucun airdrop crypto repéré dans le registre lu.}}</p>
                    <div class="table-responsive" data-tax-airdrops-table hidden><table class="table table-condensed table-striped">
                        <thead><tr><th>{{Année}}</th><th>{{Crypto}}</th><th>{{Nombre de crédits}}</th><th>{{Quantité totale hors frais}}</th></tr></thead>
                        <tbody data-tax-airdrops-rows></tbody>
                    </table></div>
                </section>
                <section data-tax-margin-summary hidden>
                    <h4>{{Résultat des opérations sur marge}}</h4>
                    <p class="help-block">{{Somme des écritures margin et des frais rollover, par année et devise du registre. Le résultat net inclut les frais visibles ; il ne prouve pas le rapprochement avec une position précise. Les positions longues et courtes ne sont pas transformées en achats ou cessions Spot. La composition du portefeuille repose sur les soldes du registre, sans reconstruction des positions ouvertes sur marge. Ce résultat n’est pas un montant fiscal à déclarer tel quel.}}</p>
                    <div class="table-responsive"><table class="table table-condensed table-striped">
                        <thead><tr><th>{{Année}}</th><th>{{Devise}}</th><th>{{Écritures}}</th><th>{{P/L brut}}</th><th>{{Frais margin}}</th><th>{{Frais rollover}}</th><th>{{Résultat net}}</th></tr></thead>
                        <tbody data-tax-margin-summary-rows></tbody>
                    </table></div>
                </section>
                <section data-tax-staking-transfers hidden>
                    <h4>{{Transferts de staking et migrations rapprochés}}</h4>
                    <p class="help-block">{{Ces transferts internes ont été rapprochés par référence Kraken ou par correspondance unique. Sans référence commune, les écritures doivent avoir le même horodatage, sauf pour les sous-types complémentaires spottostaking et stakingfromspot, qui peuvent être séparés de deux minutes au maximum. Deux écritures de sous-type migration portant le même code d’actif peuvent être séparées d’au plus une milliseconde dans la même seconde civile. Le débit et le crédit portent sur la même crypto, avec une quantité identique et sans frais. Ils ne sont pas traités comme des achats, cessions ou récompenses.}}</p>
                    <p data-tax-staking-transfers-empty hidden>{{Aucun transfert Spot ↔ staking rapproché automatiquement.}}</p>
                    <div class="table-responsive" data-tax-staking-transfers-table hidden><table class="table table-condensed table-striped">
                        <thead><tr><th>{{Date (Paris)}}</th><th>{{Crypto}}</th><th>{{Quantité}}</th><th>{{Actif débité}}</th><th>{{Actif crédité}}</th></tr></thead>
                        <tbody data-tax-staking-transfers-rows></tbody>
                    </table></div>
                </section>
                <section data-tax-delisting hidden>
                    <h4>{{Conversions et migrations rapprochées}}</h4>
                    <p class="help-block">{{Conversions USDT vers USDC : au plus 24 heures d’écart et 1 % de différence. Migration RNDR vers RENDER : quantités identiques, au plus 10 jours d’écart en août 2024. Dans les deux cas, les écritures doivent être sans frais et la paire unique. Une cession pendant une conversion reste à vérifier.}}</p>
                    <p data-tax-delisting-empty hidden>{{Aucune conversion ou migration de jeton rapprochée.}}</p>
                    <div class="table-responsive" data-tax-delisting-table hidden><table class="table table-condensed table-striped">
                        <thead><tr><th>{{Date de fin (Paris)}}</th><th>{{Actif débité}}</th><th>{{Quantité débitée}}</th><th>{{Actif crédité}}</th><th>{{Quantité créditée}}</th></tr></thead>
                        <tbody data-tax-delisting-rows></tbody>
                    </table></div>
                </section>
                <section data-tax-fiscal-review hidden>
                    <h4>{{Opérations reconnues à vérifier fiscalement}}</h4>
                    <p class="help-block">{{Ces écritures sont rapprochées et leurs frais figurent dans les soldes du registre. Le plugin ne suppose pas de traitement fiscal pour les frais d’un échange crypto-crypto ou le règlement d’une position sur marge.}}</p>
                    <div class="table-responsive"><table class="table table-condensed table-striped">
                        <thead><tr><th>{{Date (Paris)}}</th><th>{{Actifs}}</th><th>{{Montants hors frais}}</th><th>{{Frais}}</th><th>{{Motif}}</th></tr></thead>
                        <tbody data-tax-fiscal-review-rows></tbody>
                    </table></div>
                </section>
                <section data-tax-problems hidden>
                    <h4>{{Transactions à vérifier}}</h4>
                    <p class="help-block">{{Cette liste regroupe les opérations non prises en charge, les incohérences de soldes et les cessions dont la valorisation est indisponible. Les montants sont hors frais et affichés dans leur actif d’origine. Pour la marge, la liste distingue l’exécution à l’origine du rejet et les écritures dont le rapprochement global n’a pas pu être validé. Une opération signalée n’est pas nécessairement erronée dans Kraken ni imposable. La liste ne lève aucun blocage fiscal.}}</p>
                    <p data-tax-problems-empty hidden>{{Aucune transaction problématique repérée par les contrôles du plugin. Cela ne garantit pas que la déclaration fiscale est complète.}}</p>
                    <div class="table-responsive" data-tax-problems-table hidden><table class="table table-condensed table-striped">
                        <thead><tr><th>{{Date (Paris)}}</th><th>{{Source Kraken}}</th><th>{{Type / sens}}</th><th>{{Actif(s) / paire}}</th><th>{{Montant(s) hors frais}}</th><th>{{Frais}}</th><th>{{Motif}}</th><th>{{Indices de rapprochement}}</th></tr></thead>
                        <tbody data-tax-problems-rows></tbody>
                    </table></div>
                </section>
                <h4>{{Suivi du portefeuille Kraken (EUR)}}</h4>
                <p class="help-block">{{Mouvements depuis la première année disponible du registre, y compris avant 2019. Un montant nul signifie qu’aucun montant n’a été repéré pour cette colonne ; des opérations non reconnues peuvent manquer. Les dépôts et retraits EUR sont hors frais ; leur différence n’est pas le prix d’acquisition fiscal. La valeur indicative des cryptos Kraken au 31 décembre ou à la date du calcul repose sur les soldes réconciliés. Si les transactions publiques ne donnent pas de cours, le plugin peut utiliser le dernier point antérieur du graphique journalier EUR du site Kraken, datant de moins de 48 heures, via un endpoint interne non documenté. La source est indiquée dans le tableau. Si des cours manquent, le sous-total ne couvre que les actifs valorisés.}}</p>
                <div class="table-responsive"><table class="table table-condensed table-striped">
                    <thead><tr><th>{{Année}}</th><th>{{Dépôts EUR}}</th><th>{{Retraits EUR}}</th><th>{{Dépôts − retraits}}</th><th>{{Achats repérés, frais EUR inclus}}</th><th>{{Ventes nettes repérées}}</th><th>{{Capital fiscal restant}}</th><th>{{Valeur crypto estimée}}</th></tr></thead>
                    <tbody data-tax-portfolio></tbody>
                </table></div>
                <section data-tax-crypto-transfers hidden
                         data-deposit="{{Dépôt}}" data-withdrawal="{{Retrait}}">
                    <h4>{{Dépôts et retraits crypto repérés}}</h4>
                    <p class="help-block">{{Rapprochez ces mouvements avec vos autres comptes et portefeuilles. Le registre Kraken seul ne permet pas de déterminer leur contrepartie ni leur effet sur le capital fiscal. Les quantités sont prises en compte dans les soldes Kraken, mais le capital fiscal reste à vérifier.}}</p>
                    <p data-tax-crypto-transfers-empty hidden>{{Aucun dépôt ou retrait crypto repéré dans le registre lu.}}</p>
                    <div class="table-responsive" data-tax-crypto-transfers-table hidden><table class="table table-condensed table-striped">
                        <thead><tr><th>{{Date (Paris)}}</th><th>{{Mouvement}}</th><th>{{Actif}}</th><th>{{Quantité hors frais}}</th><th>{{Frais (dans le même actif)}}</th></tr></thead>
                        <tbody data-tax-crypto-transfers-rows></tbody>
                    </table></div>
                </section>
                <h4>{{Détail des cessions EUR repérées depuis 2019}}</h4>
                <table class="table" hidden data-tax-detail-template>
                    <thead><tr><th>{{Date (Paris)}}</th><th>{{Actif}}</th><th>{{Prix brut}}</th><th>{{Frais}}</th><th>{{Prix net}}</th><th>{{Valeur du portefeuille}}</th><th>{{Capital avant cession}}</th><th>{{Capital récupéré}}</th><th>{{Gain / perte}}</th></tr></thead>
                    <tbody></tbody>
                </table>
                <div data-tax-details></div>
            </div>
        <?php } ?>
    </section>
    </div>
</div>
<?php
include_file('desktop/common', 'ui', 'js');
include_file('desktop', 'krakenPanel', 'js', 'kraken');
?>
