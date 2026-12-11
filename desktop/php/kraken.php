<?php
if (!isConnect('admin')) {
    throw new Exception('{{401 - Accès non autorisé}}');
}
$plugin = plugin::byId('kraken');
sendVarToJS('eqType', $plugin->getId());
$equipments = eqLogic::byType($plugin->getId());
include_file('desktop', 'kraken', 'css', 'kraken');
?>

<div class="row row-overflow">
    <div class="col-xs-12 eqLogicThumbnailDisplay">
        <legend><i class="fas fa-cog"></i> {{Gestion}}</legend>
        <div class="eqLogicThumbnailContainer">
            <div id="krakenAddEquipment" class="cursor logoPrimary">
                <i class="fas fa-plus-circle"></i><br><span>{{Ajouter}}</span>
            </div>
            <div class="cursor eqLogicAction logoSecondary" data-action="gotoPluginConf">
                <i class="fas fa-wrench"></i><br><span>{{Configuration}}</span>
            </div>
        </div>
        <legend><i class="fas fa-wallet"></i> {{Mes équipements Kraken}}</legend>
        <div class="eqLogicThumbnailContainer">
            <?php foreach ($equipments as $equipment) { ?>
                <?php
                if ($equipment->isWallet()) {
                    $badge = ['wallet', 'wallet', __('Portefeuille Kraken', __FILE__)];
                } elseif ($equipment->isValuation()) {
                    $badge = ['valuation', 'chart-line', __('Valorisation en devise', __FILE__)];
                } elseif ($equipment->isAllocation()) {
                    $badge = ['allocation', 'percent', __('Répartition en %', __FILE__)];
                } else {
                    $badge = null;
                }
                ?>
                <div class="eqLogicDisplayCard cursor kraken-equipment-card<?= $badge === null ? '' : ' kraken-equipment-card-' . $badge[0] ?> <?= $equipment->getIsEnable() ? '' : 'disableCard' ?>" data-eqLogic_id="<?= (int) $equipment->getId() ?>">
                    <span class="kraken-equipment-image">
                        <img src="<?= htmlspecialchars($equipment->getImage(), ENT_QUOTES, 'UTF-8') ?>" alt="">
                        <?php if ($badge !== null) { ?>
                            <span class="kraken-equipment-type-badge" title="<?= htmlspecialchars($badge[2], ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars($badge[2], ENT_QUOTES, 'UTF-8') ?>">
                                <i class="fas fa-<?= $badge[1] ?>" aria-hidden="true"></i>
                            </span>
                        <?php } ?>
                    </span>
                    <br><span class="name"><?= htmlspecialchars($equipment->getName(), ENT_QUOTES, 'UTF-8') ?></span>
                </div>
            <?php } ?>
        </div>
    </div>

    <div class="col-xs-12 eqLogic" style="display:none;">
        <div class="input-group pull-right" style="display:inline-flex;">
            <span class="input-group-btn">
                <a class="btn btn-sm btn-success eqLogicAction roundedLeft" data-action="save"><i class="fas fa-check-circle"></i> {{Sauvegarder}}</a>
                <a class="btn btn-sm btn-danger eqLogicAction roundedRight" data-action="remove"><i class="fas fa-minus-circle"></i> {{Supprimer}}</a>
            </span>
        </div>
        <ul class="nav nav-tabs" role="tablist">
            <li><a href="#" class="eqLogicAction" data-action="returnToThumbnailDisplay" title="{{Retour}}"><i class="fas fa-arrow-circle-left"></i></a></li>
            <li class="active"><a href="#eqlogictab" role="tab" data-toggle="tab">{{Équipement}}</a></li>
            <li><a href="#commandtab" role="tab" data-toggle="tab">{{Commandes}}</a></li>
        </ul>
        <div class="tab-content">
            <div class="tab-pane active" id="eqlogictab" role="tabpanel">
                <form class="form-horizontal">
                    <fieldset class="col-lg-6">
                        <legend>{{Paramètres généraux}}</legend>
                        <input class="eqLogicAttr" data-l1key="id" type="hidden">
                        <div class="form-group">
                            <label class="col-sm-4 control-label" for="krakenName">{{Nom de l’équipement}}</label>
                            <div class="col-sm-7">
                                <input id="krakenName" class="eqLogicAttr form-control" data-l1key="name" type="text">
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="col-sm-4 control-label" for="krakenEquipmentType">{{Type d’équipement}}</label>
                            <div class="col-sm-7">
                                <select id="krakenEquipmentType" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="equipmentType">
                                    <option value="">{{Sélectionner un type}}</option>
                                    <option value="wallet">{{Portefeuille Kraken}}</option>
                                    <option value="valuation">{{Valorisation en devise}}</option>
                                    <option value="allocation">{{Répartition en %}}</option>
                                </select>
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="col-sm-4 control-label" for="krakenObject">{{Objet parent}}</label>
                            <div class="col-sm-7">
                                <select id="krakenObject" class="eqLogicAttr form-control" data-l1key="object_id">
                                    <option value="">{{Aucun}}</option>
                                    <?php foreach (jeeObject::buildTree(null, false) as $object) { ?>
                                        <option value="<?= (int) $object->getId() ?>"><?= str_repeat('&nbsp;&nbsp;', (int) $object->getConfiguration('parentNumber')) . htmlspecialchars($object->getName(), ENT_QUOTES, 'UTF-8') ?></option>
                                    <?php } ?>
                                </select>
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="col-sm-4 control-label">{{Options}}</label>
                            <div class="col-sm-7">
                                <label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="isEnable"> {{Activer}}</label>
                                <label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="isVisible"> {{Visible}}</label>
                            </div>
                        </div>
                        <div class="form-group" id="krakenSortAssetCommands" hidden>
                            <label class="col-sm-4 control-label" for="krakenSortAtSave">{{Ordre des commandes}}</label>
                            <div class="col-sm-7">
                                <label class="checkbox-inline">
                                    <input id="krakenSortAtSave" type="checkbox" class="eqLogicAttr" data-l1key="configuration" data-l2key="sortAssetCommandsAtSave">
                                    {{Trier par valeur décroissante à la sauvegarde}}
                                </label>
                                <p class="help-block">{{Place « Dernière actualisation réussie » en dernier.}}</p>
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="col-sm-4 control-label" for="krakenAutoRefresh">{{Auto-actualisation}}</label>
                            <div class="col-sm-7">
                                <div class="input-group">
                                    <input id="krakenAutoRefresh" type="text" class="eqLogicAttr form-control roundedLeft" data-l1key="configuration" data-l2key="autorefresh" placeholder="* * * * *">
                                    <span class="input-group-btn">
                                        <a class="btn btn-default cursor jeeHelper roundedRight" data-helper="cron" title="{{Assistant cron}}">
                                            <i class="fas fa-question-circle"></i>
                                        </a>
                                    </span>
                                </div>
                                <p class="help-block">{{Laissez vide pour actualiser cet équipement toutes les minutes.}}</p>
                            </div>
                        </div>
                    </fieldset>
                    <fieldset class="col-lg-6" id="krakenCredentials" hidden>
                        <legend>{{Identifiants Kraken}}</legend>
                        <div class="form-group">
                            <label class="col-sm-4 control-label" for="krakenApiKey">{{Clé API}}</label>
                            <div class="col-sm-7">
                                <input id="krakenApiKey" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="newApiKey" type="password" autocomplete="new-password">
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="col-sm-4 control-label" for="krakenApiSecret">{{Secret API}}</label>
                            <div class="col-sm-7">
                                <input id="krakenApiSecret" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="newApiSecret" type="password" autocomplete="new-password">
                                <p class="help-block">{{Dans Kraken Pro, utilisez une clé dédiée et cochez « Interroger les fonds » (Query Funds) dans la section « Fonds ». Pour la valorisation Spot + Earn, activez aussi « Interface WebSocket » (WebSocket interface - On).}}</p>
                                <p class="help-block">{{N’activez aucune permission d’ordre, de dépôt ou de retrait. Laissez les deux champs vides pour conserver les identifiants existants.}}</p>
                            </div>
                        </div>
                    </fieldset>
                    <fieldset class="col-lg-6" id="krakenValuation" hidden>
                        <legend>{{Valorisation du portefeuille}}</legend>
                        <div class="form-group">
                            <label class="col-sm-4 control-label" for="krakenWallet">{{Portefeuille source}}</label>
                            <div class="col-sm-7">
                                <select id="krakenWallet" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="walletId">
                                    <option value="">{{Sélectionner un portefeuille}}</option>
                                    <?php foreach ($equipments as $equipment) { ?>
                                        <?php if ($equipment->isWallet()) { ?>
                                            <option value="<?= (int) $equipment->getId() ?>"><?= htmlspecialchars($equipment->getHumanName(), ENT_QUOTES, 'UTF-8') ?></option>
                                        <?php } ?>
                                    <?php } ?>
                                </select>
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="col-sm-4 control-label" for="krakenQuoteCurrency">{{Unité de valorisation}}</label>
                            <div class="col-sm-7">
                                <select id="krakenQuoteCurrency" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="quoteCurrency">
                                    <option value="">{{Sélectionner une unité}}</option>
                                </select>
                                <p class="help-block">{{Affiche une valeur estimée par actif, à partir des cours publics de Kraken.}}</p>
                                <p id="krakenQuoteStatus" class="help-block" aria-live="polite"
                                    data-loading="{{Chargement des unités disponibles…}}"
                                    data-busy="{{Une actualisation est en cours. Nouvelle tentative…}}"
                                    data-error="{{Impossible de charger les unités disponibles.}}"
                                    data-empty="{{Aucune unité de valorisation avec une paire directe pour ce portefeuille.}}"></p>
                            </div>
                        </div>
                    </fieldset>
                    <fieldset class="col-lg-6" id="krakenAllocation" hidden>
                        <legend>{{Répartition du portefeuille}}</legend>
                        <div class="form-group">
                            <label class="col-sm-4 control-label" for="krakenSourceValuation">{{Valorisation source}}</label>
                            <div class="col-sm-7">
                                <select id="krakenSourceValuation" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="valuationId">
                                    <option value="">{{Sélectionner une valorisation}}</option>
                                    <?php foreach ($equipments as $equipment) { ?>
                                        <?php if ($equipment->isValuation()) { ?>
                                            <option value="<?= (int) $equipment->getId() ?>"><?= htmlspecialchars($equipment->getHumanName(), ENT_QUOTES, 'UTF-8') ?></option>
                                        <?php } ?>
                                    <?php } ?>
                                </select>
                                <p class="help-block">{{Crée une commande en pourcentage par actif selon l’unité de la valorisation choisie.}}</p>
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="col-sm-4 control-label" for="krakenAllocationPie">{{Widget}}</label>
                            <div class="col-sm-7">
                                <label class="checkbox-inline">
                                    <input id="krakenAllocationPie" type="checkbox" class="eqLogicAttr" data-l1key="display" data-l2key="allocationPie">
                                    {{Afficher le camembert de répartition}}
                                </label>
                                <p class="help-block">{{Remplace l’affichage standard de la tuile par le camembert.}}</p>
                            </div>
                        </div>
                    </fieldset>
                </form>
            </div>
            <div class="tab-pane" id="commandtab" role="tabpanel">
                <p>{{Les commandes par actif apparaissent après la sauvegarde d’un équipement actif et configuré. Si de nouveaux actifs apparaissent ensuite, rechargez la page pour les voir.}}</p>
                <div class="table-responsive">
                    <table id="table_cmd" class="table table-bordered table-condensed"></table>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include_file('desktop', 'kraken', 'js', 'kraken'); ?>
<?php include_file('core', 'plugin.template', 'js'); ?>
