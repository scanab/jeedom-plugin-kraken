<?php
if (!isConnect('admin')) {
    throw new Exception('{{401 - Accès non autorisé}}');
}
$plugin = plugin::byId('kraken');
sendVarToJS('eqType', $plugin->getId());
$wallets = eqLogic::byType($plugin->getId());
?>

<div class="row row-overflow">
    <div class="col-xs-12 eqLogicThumbnailDisplay">
        <legend><i class="fas fa-cog"></i> {{Gestion}}</legend>
        <div class="eqLogicThumbnailContainer">
            <div class="cursor eqLogicAction logoPrimary" data-action="add">
                <i class="fas fa-plus-circle"></i><br><span>{{Ajouter}}</span>
            </div>
            <div class="cursor eqLogicAction logoSecondary" data-action="gotoPluginConf">
                <i class="fas fa-wrench"></i><br><span>{{Configuration}}</span>
            </div>
        </div>
        <legend><i class="fas fa-wallet"></i> {{Mes portefeuilles Kraken}}</legend>
        <div class="eqLogicThumbnailContainer">
            <?php foreach ($wallets as $wallet) { ?>
                <div class="eqLogicDisplayCard cursor <?= $wallet->getIsEnable() ? '' : 'disableCard' ?>" data-eqLogic_id="<?= (int) $wallet->getId() ?>">
                    <img src="<?= htmlspecialchars($wallet->getImage(), ENT_QUOTES, 'UTF-8') ?>" alt="">
                    <br><span class="name"><?= htmlspecialchars($wallet->getName(), ENT_QUOTES, 'UTF-8') ?></span>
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
                    </fieldset>
                    <fieldset class="col-lg-6">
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
                                <p class="help-block">{{Utilisez une clé dédiée avec la seule permission « Query Funds ». Laissez les deux champs vides pour conserver les identifiants existants.}}</p>
                            </div>
                        </div>
                    </fieldset>
                </form>
            </div>
            <div class="tab-pane" id="commandtab" role="tabpanel">
                <p>{{Les commandes de solde apparaissent après la première actualisation. Si nécessaire, rechargez la page pour voir les nouvelles commandes.}}</p>
                <div class="table-responsive">
                    <table id="table_cmd" class="table table-bordered table-condensed"></table>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include_file('core', 'plugin.template', 'js'); ?>
