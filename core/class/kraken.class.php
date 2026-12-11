<?php

use Jeedom\Kraken\Api;
use Jeedom\Kraken\Market;

require_once __DIR__ . '/krakenApi.class.php';
require_once __DIR__ . '/krakenMarket.class.php';

class kraken extends eqLogic
{
    private const BALANCE_PREFIX = 'balance:';
    private const VALUE_PREFIX = 'valuation:';
    private const ALLOCATION_PREFIX = 'allocation:';
    private const CREDENTIALS = 'walletCredentials';
    private const DEFAULT_REFRESH_SCHEDULE = '* * * * *';

    public static function cron(): void
    {
        $now = new DateTimeImmutable();
        $snapshots = [];
        foreach (self::byType('kraken', true) as $equipment) {
            try {
                if (!$equipment->isRefreshDue($now)) {
                    continue;
                }
                $valuation = $equipment->isAllocation() ? $equipment->getSourceValuation() : $equipment;
                $isValuation = $valuation->isValuation();
                $source = $isValuation ? $valuation->getSourceWallet() : $valuation;
                $credentials = $source->getConfiguration(self::CREDENTIALS);
                if ($credentials === '' || (is_string($credentials)
                    && $source->getStatus('krakenRejectedCredentials') === hash('sha256', $credentials))) {
                    continue;
                }
                if (!$isValuation) {
                    $equipment->refreshWallet();
                    continue;
                }
                $id = $source->getId();
                if (!isset($snapshots[$id])) {
                    try {
                        $snapshots[$id] = $source->refreshWallet(true);
                    } catch (Exception $e) {
                        $snapshots[$id] = $e;
                    }
                }
                if ($snapshots[$id] instanceof Exception) {
                    throw $snapshots[$id];
                }
                if ($equipment->isAllocation()) {
                    $equipment->refreshAllocation($snapshots[$id]);
                } else {
                    $equipment->refreshValuation($snapshots[$id]);
                }
            } catch (Exception $e) {
                log::add('kraken', 'error', $equipment->getHumanName() . ' : ' . $e->getMessage());
            }
        }
    }

    public function isValuation(): bool
    {
        return $this->getConfiguration('equipmentType') === 'valuation';
    }

    public function isAllocation(): bool
    {
        return $this->getConfiguration('equipmentType') === 'allocation';
    }

    public function isWallet(): bool
    {
        return $this->getConfiguration('equipmentType') === 'wallet'
            || ($this->getConfiguration('equipmentType') === '' && $this->getConfiguration(self::CREDENTIALS) !== '');
    }

    private function hasAllocationPie(): bool
    {
        return $this->isAllocation() && $this->getDisplay('allocationPie') == 1;
    }

    public function toHtml($_version = 'dashboard')
    {
        if (!$this->hasAllocationPie()) {
            return parent::toHtml($_version);
        }
        $replace = $this->preToHtml($_version);
        if (!is_array($replace)) {
            return $replace;
        }

        $_version = jeedom::versionAlias($_version);
        $mobile = $_version === 'mobile';
        $replace['#tileSize#'] = $mobile ? '' : 'width:' . $replace['#width#'] . ';height:' . $replace['#height#'] . ';';
        $replace['#nameClass#'] = $mobile ? '' : 'reportModeVisible';
        $replace['#nameLinkHidden#'] = $mobile ? 'hidden' : '';
        $replace['#refreshHidden#'] = $replace['#refresh_id#'] === '' ? 'hidden' : '';
        $replace['#refreshLabel#'] = htmlspecialchars(__('Actualiser', __FILE__), ENT_QUOTES, 'UTF-8');
        $replace['#pie#'] = $this->renderAllocationPie();
        return $this->postToHtml($_version, template_replace($replace, getTemplate('core', 'dashboard', 'allocationPie', 'kraken')));
    }

    private function renderAllocationPie(): string
    {
        $points = [];
        foreach ($this->getCmd('info') as $cmd) {
            $logicalId = $cmd->getLogicalId();
            if (strpos($logicalId, self::ALLOCATION_PREFIX) !== 0) {
                continue;
            }
            $value = $cmd->getCache('value');
            if (!is_numeric($value)) {
                continue;
            }
            $share = (float) $value;
            if (!($share > 0.0 && $share <= 100.0)) {
                continue;
            }
            $point = [
                'name' => substr($logicalId, strlen(self::ALLOCATION_PREFIX)),
                'y' => $share,
                'showInLegend' => (bool) $cmd->getIsVisible(),
            ];
            if (!$cmd->getIsVisible()) {
                $point['color'] = 'rgba(127,127,127,0.35)';
            }
            $points[] = $point;
        }
        if ($points === []) {
            return '<p class="kraken-allocation-pie">' . __('Aucune part positive à afficher.', __FILE__) . '</p>';
        }

        usort($points, static function (array $left, array $right): int {
            return $right['y'] <=> $left['y'];
        });
        $data = json_encode($points, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $chartLabel = htmlspecialchars(__('Répartition des actifs du portefeuille.', __FILE__), ENT_QUOTES, 'UTF-8');
        $seriesName = json_encode(__('Répartition', __FILE__), JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $centerCaption = json_encode(__('du portefeuille', __FILE__), JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $chartUnavailable = json_encode(__('Graphique indisponible : Highcharts est introuvable.', __FILE__), JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return '<div class="kraken-allocation-pie" style="width:100%;height:100%;min-height:190px;flex:1">'
            . '<div class="kraken-allocation-chart" role="img" aria-label="' . $chartLabel . '" style="width:100%;height:100%;min-height:190px"></div>'
            . '<script>(function(){'
            . 'const host=document.querySelector(\'.eqLogic[data-eqLogic_uid="#uid#"] .kraken-allocation-chart\');'
            . 'const points=' . $data . ';'
            . 'if(!host)return;if(typeof Highcharts==="undefined"){host.textContent=' . $chartUnavailable . ';return;}'
            . 'const tile=host.closest(".eqLogic-widget");'
            . 'const textColor=getComputedStyle(tile).color;'
            . 'Highcharts.chart(host,{chart:{type:"pie",backgroundColor:"transparent",animation:false,spacing:[4,4,0,4],style:{fontFamily:"inherit"},'
            . 'events:{render:function(){const center=this.series[0].center;if(!center)return;'
            . 'const total=points.reduce((sum,point)=>sum+point.y,0).toFixed(0)+"%";'
            . 'if(!this.krakenTotalLabel)this.krakenTotalLabel=this.renderer.text(total,0,0).attr({align:"center"}).css({color:textColor,fontSize:"20px",fontWeight:"600"}).add();'
            . 'this.krakenTotalLabel.attr({text:total,x:center[0],y:center[1]+7});'
            . 'if(!this.krakenCaption)this.krakenCaption=this.renderer.text(' . $centerCaption . ',0,0).attr({align:"center"}).css({color:textColor,fontSize:"10px"}).add();'
            . 'this.krakenCaption.attr({x:center[0],y:center[1]+22});'
            . '}}},'
            . 'title:{text:null},credits:{enabled:false},exporting:{enabled:false},tooltip:{backgroundColor:getComputedStyle(tile).backgroundColor,'
            . 'borderColor:textColor,style:{color:textColor},pointFormat:"<b>{point.name}</b>: {point.y:.2f}%"},'
            . 'legend:{enabled:true,align:"center",verticalAlign:"bottom",layout:"horizontal",maxHeight:48,itemWidth:100,padding:2,margin:4,itemDistance:8,'
            . 'labelFormatter:function(){return this.name+"  "+Highcharts.numberFormat(this.y,2)+"%";},'
            . 'itemStyle:{color:textColor,fontSize:"11px",fontWeight:"400",textOverflow:"ellipsis"},symbolHeight:8,symbolWidth:8,symbolRadius:4,'
            . 'navigation:{activeColor:textColor,animation:false,arrowSize:10}},'
            . 'plotOptions:{pie:{innerSize:"62%",borderWidth:2,borderColor:textColor,showInLegend:true,dataLabels:{enabled:false},'
            . 'states:{hover:{brightness:0.12},inactive:{opacity:0.55}}},series:{animation:false,states:{inactive:{opacity:1}}}},'
            . 'series:[{name:' . $seriesName . ',data:points,showInLegend:true}]});'
            . '})();</script></div>';
    }

    private function isRefreshDue(DateTimeImmutable $now): bool
    {
        [$cron, $year] = $this->getRefreshSchedule();
        return ($year === '*' || $year === $now->format('Y')) && $cron->isDue($now);
    }

    /** @return array{Cron\CronExpression, string} */
    private function getRefreshSchedule(): array
    {
        $schedule = $this->getConfiguration('autorefresh');
        $error = __('Expression cron d’auto-actualisation invalide.', __FILE__);
        if (!is_string($schedule)) {
            throw new RuntimeException($error);
        }
        $schedule = trim($schedule);
        $fields = preg_split('/\s+/', $schedule === '' ? self::DEFAULT_REFRESH_SCHEDULE : $schedule);
        // L’assistant Jeedom ajoute l’année pour une exécution ponctuelle.
        $year = $fields[5] ?? '*';
        if (count($fields) < 5 || count($fields) > 6 || !preg_match('/\A(?:\*|[0-9]{4})\z/', $year)) {
            throw new RuntimeException($error);
        }
        try {
            return [new Cron\CronExpression(implode(' ', array_slice($fields, 0, 5)), new Cron\FieldFactory()), $year];
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException($error, 0, $e);
        }
    }

    public function preSave()
    {
        $apiKey = $this->getConfiguration('newApiKey');
        $apiSecret = $this->getConfiguration('newApiSecret');
        // Ne jamais conserver les champs de saisie : Jeedom sérialise la configuration de l’équipement.
        $this->setConfiguration('newApiKey', null);
        $this->setConfiguration('newApiSecret', null);
        $this->getRefreshSchedule();

        if ($this->getConfiguration('equipmentType') === '' && $this->isWallet()) {
            $this->setConfiguration('equipmentType', 'wallet');
        }
        if (!in_array($this->getConfiguration('equipmentType'), ['wallet', 'valuation', 'allocation'], true)) {
            throw new RuntimeException(__('Sélectionnez un type d’équipement Kraken.', __FILE__));
        }
        if ($this->isValuation() || $this->isAllocation()) {
            if ($this->getConfiguration(self::CREDENTIALS) !== '') {
                throw new RuntimeException(__('Créez un équipement distinct pour la valorisation de ce portefeuille.', __FILE__));
            }
            if ($this->isAllocation()) {
                $this->getSourceValuation();
            } else {
                $this->getSourceWallet();
                $this->getValuationCurrency();
            }
            return;
        }
        if ($this->getConfiguration('walletId') !== '' || $this->getConfiguration('valuationId') !== '') {
            throw new RuntimeException(__('Le type de cet équipement Kraken ne peut pas être modifié.', __FILE__));
        }
        if (!is_string($apiKey) || !is_string($apiSecret)) {
            throw new RuntimeException(__('Identifiants Kraken invalides.', __FILE__));
        }
        $apiKey = trim($apiKey);
        $apiSecret = trim($apiSecret);
        if ($apiKey === '' && $apiSecret === '') {
            return;
        }
        if ($apiKey === '' || $apiSecret === '') {
            throw new RuntimeException(__('Renseignez la clé API et le secret Kraken ensemble.', __FILE__));
        }

        Api::decodeSecret($apiKey, $apiSecret);
        $encrypted = utils::encrypt(json_encode([$apiKey, $apiSecret], JSON_THROW_ON_ERROR));
        $this->setConfiguration(self::CREDENTIALS, $encrypted);
    }

    public function postSave()
    {
        $this->ensureCommand('refresh', __('Actualiser', __FILE__), 'action', 'other');
        $this->ensureCommand('last_refresh', __('Dernière actualisation réussie', __FILE__), 'info', 'string');
        if ($this->isValuation()) {
            $this->ensureCommand('unpriced_assets', __('Actifs sans cours', __FILE__), 'info', 'string');
        }
    }

    public function postAjax(): void
    {
        if (!$this->getIsEnable() || (!$this->isValuation() && !$this->isAllocation() && $this->getConfiguration(self::CREDENTIALS) === '')) {
            return;
        }

        try {
            $this->refresh();
        } catch (RuntimeException $e) {
            $message = __('Équipement sauvegardé, mais l’actualisation a échoué :', __FILE__) . ' ' . $e->getMessage();
            log::add('kraken', 'error', $this->getHumanName() . ' : ' . $message);
            throw new RuntimeException($message, 0, $e);
        }
    }

    public function refresh(): void
    {
        if (!$this->getIsEnable()) {
            throw new RuntimeException(__('Activez l’équipement avant de l’actualiser.', __FILE__));
        }
        if ($this->isAllocation()) {
            $this->refreshAllocation($this->getSourceValuation()->getSourceWallet()->refreshWallet(true));
        } elseif ($this->isValuation()) {
            $this->getValuationCurrency();
            $source = $this->getSourceWallet();
            $source->refreshWallet();
            $this->refreshValuation($source->refreshWallet(true));
        } elseif ($this->isWallet()) {
            $this->refreshWallet();
        } else {
            throw new RuntimeException(__('Sélectionnez un type d’équipement Kraken.', __FILE__));
        }
    }

    private function getSourceValuation(): self
    {
        $id = $this->getConfiguration('valuationId');
        $source = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false ? self::byId($id) : null;
        if (!$source instanceof self || !$source->isValuation() || $source->getId() == $this->getId() || !$source->getIsEnable()) {
            throw new RuntimeException(__('Sélectionnez un équipement de valorisation source actif.', __FILE__));
        }
        return $source;
    }

    private function refreshAllocation(array $balances): void
    {
        $source = $this->getSourceValuation();
        [$values, $unpriced] = Market::valueHoldings($balances, $source->getValuationCurrency());
        if ($unpriced !== []) {
            throw new RuntimeException(__('Répartition non actualisée : certains actifs sont sans cours.', __FILE__));
        }
        $total = array_sum($values);
        if (!is_finite($total) || $total < 0) {
            throw new RuntimeException(__('Total invalide pour la répartition.', __FILE__));
        }
        $percentages = [];
        foreach ($values as $asset => $value) {
            $percentages[$asset] = $total > 0 ? ($value / $total) * 100 : 0.0;
        }
        $changed = $this->updateAssetCommands(self::ALLOCATION_PREFIX, __('Part', __FILE__), $percentages, '%');
        $this->updateRefreshDate();
        if ($changed && $this->hasAllocationPie()) {
            $this->refreshWidget();
        }
    }

    private function getSourceWallet(): self
    {
        return self::findSourceWallet($this->getConfiguration('walletId'), $this->getId());
    }

    private static function findSourceWallet($id, $excludedId = null): self
    {
        $source = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false ? self::byId($id) : null;
        if (!$source instanceof self || !$source->isWallet() || ($excludedId !== null && $source->getId() == $excludedId)) {
            throw new RuntimeException(__('Sélectionnez un portefeuille Kraken source, différent de cet équipement.', __FILE__));
        }
        if (!$source->getIsEnable()) {
            throw new RuntimeException(__('Le portefeuille Kraken source doit être activé.', __FILE__));
        }
        if ($source->getConfiguration(self::CREDENTIALS) === '') {
            throw new RuntimeException(__('Renseignez les identifiants API du portefeuille Kraken source.', __FILE__));
        }
        return $source;
    }

    public static function getQuoteCurrencies($walletId): array
    {
        return Market::quoteCurrencies(self::findSourceWallet($walletId)->refreshWallet(true));
    }

    private function getValuationCurrency(): string
    {
        $currency = $this->getConfiguration('quoteCurrency');
        if (!is_string($currency) || !preg_match('/\A[A-Za-z0-9._-]{1,32}\z/', $currency)) {
            throw new RuntimeException(__('Sélectionnez une unité de valorisation valide.', __FILE__));
        }
        return $currency;
    }

    private function refreshWallet(bool $snapshotOnly = false): array
    {
        $encrypted = $this->getConfiguration(self::CREDENTIALS);
        if ($encrypted === '') {
            throw new RuntimeException(__('Renseignez la clé API et le secret dans l’équipement Kraken.', __FILE__));
        }
        $decrypted = is_string($encrypted) && strpos($encrypted, 'crypt:') === 0 ? utils::decrypt($encrypted) : null;
        $credentials = is_string($decrypted) ? json_decode($decrypted, true) : null;
        if (!is_array($credentials) || !isset($credentials[0], $credentials[1])
            || !is_string($credentials[0]) || !is_string($credentials[1])) {
            throw new RuntimeException(__('Impossible de relire les identifiants Kraken. Renseignez-les à nouveau.', __FILE__));
        }

        $handle = @fopen(jeedom::getTmpFolder('kraken') . '/nonce', 'c+');
        if ($handle === false) {
            throw new RuntimeException(__('Impossible d’ouvrir le fichier de nonce Kraken.', __FILE__));
        }
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException(__('Une actualisation Kraken est déjà en cours. Réessayez dans quelques secondes.', __FILE__));
            }
            $previous = stream_get_contents($handle);
            if ($previous === false || ($previous !== '' && !preg_match('/\A[0-9]{1,15}\z/', $previous))) {
                throw new RuntimeException(__('Impossible de lire le dernier nonce Kraken.', __FILE__));
            }
            $nonce = sprintf('%.0f', max(floor(microtime(true) * 1000), (float) $previous + 1));
            if (!rewind($handle) || !ftruncate($handle, 0)
                || fwrite($handle, $nonce) !== strlen($nonce) || !fflush($handle)) {
                throw new RuntimeException(__('Impossible de sauvegarder le nonce Kraken.', __FILE__));
            }
            try {
                $balances = $snapshotOnly
                    ? Api::getWalletBalances($credentials[0], $credentials[1], $nonce)
                    : Api::getBalances($credentials[0], $credentials[1], $nonce);
            } catch (RuntimeException $e) {
                if ($e->getCode() === Api::INVALID_CREDENTIALS) {
                    $this->setStatus('krakenRejectedCredentials', hash('sha256', $encrypted));
                }
                throw $e;
            }
            if (!$snapshotOnly) {
                $this->updateAssetCommands(self::BALANCE_PREFIX, __('Solde', __FILE__), $balances);
                $this->updateRefreshDate();
            }
            $this->setStatus('krakenRejectedCredentials', '');
            return $balances;
        } finally {
            fclose($handle);
        }
    }

    private function refreshValuation(array $balances): void
    {
        $currency = $this->getValuationCurrency();
        [$values, $unpriced] = Market::valueHoldings($balances, $currency);
        $this->updateAssetCommands(self::VALUE_PREFIX, __('Valeur', __FILE__), $values, $currency, $unpriced);
        $status = $this->ensureCommand('unpriced_assets', __('Actifs sans cours', __FILE__), 'info', 'string');
        $this->checkAndUpdateCmd($status, $unpriced === [] ? __('Aucun', __FILE__) : implode(', ', array_keys($unpriced)));
        if ($unpriced === []) {
            $total = array_sum($values);
            if (!is_finite($total)) {
                throw new RuntimeException(__('Le total de la valorisation est hors limites.', __FILE__));
            }
            $totalCmd = $this->ensureCommand('valuation_total', __('Total', __FILE__), 'info', 'numeric', $currency);
            $this->updateAssetCommand($totalCmd, $total, $currency);
        }
        $this->updateRefreshDate();
    }

    private function updateAssetCommands(string $prefix, string $label, array $values, ?string $currency = null, array $unpriced = []): bool
    {
        $existing = [];
        foreach ($this->getCmd('info') as $cmd) {
            $logicalId = $cmd->getLogicalId();
            if (strpos($logicalId, $prefix) === 0) {
                $existing[substr($logicalId, strlen($prefix))] = $cmd;
            }
        }

        $changed = false;
        foreach ($values as $asset => $amount) {
            $cmd = $existing[$asset] ?? $this->ensureCommand(
                $prefix . $asset,
                $label . ' ' . $asset,
                'info',
                'numeric',
                $currency ?? (string) $asset
            );
            $changed = $this->updateAssetCommand($cmd, $amount, $currency) || $changed;
            unset($existing[$asset]);
        }
        foreach (array_diff_key($existing, $unpriced) as $cmd) {
            $changed = $this->updateAssetCommand($cmd, '0', $currency) || $changed;
        }
        return $changed;
    }

    private function updateAssetCommand(krakenCmd $cmd, $amount, ?string $currency): bool
    {
        if ($currency !== null && $cmd->getUnite() !== $currency) {
            $cmd->setUnite($currency);
            $cmd->save();
            $cmd->event($amount);
            return true;
        }
        return $this->checkAndUpdateCmd($cmd, $amount);
    }

    private function updateRefreshDate(): void
    {
        $lastRefresh = $this->ensureCommand('last_refresh', __('Dernière actualisation réussie', __FILE__), 'info', 'string');
        $this->checkAndUpdateCmd($lastRefresh, date('Y-m-d H:i:s'));
    }

    private function ensureCommand(string $logicalId, string $name, string $type, string $subType, string $unit = ''): krakenCmd
    {
        $cmd = $this->getCmd($type, $logicalId);
        if (is_object($cmd)) {
            return $cmd;
        }
        $cmd = new krakenCmd();
        $cmd->setEqLogic_id($this->getId());
        $cmd->setLogicalId($logicalId);
        $cmd->setName($name);
        $cmd->setType($type);
        $cmd->setSubType($subType);
        $cmd->setUnite($unit);
        $cmd->setIsVisible(1);
        $cmd->setIsHistorized($type === 'info' && $subType === 'numeric' ? 1 : 0);
        $cmd->save();
        return $cmd;
    }
}

class krakenCmd extends cmd
{
    public function dontRemoveCmd()
    {
        return true;
    }

    public function execute($_options = [])
    {
        if ($this->getLogicalId() === 'refresh') {
            $this->getEqLogic()->refresh();
        }
    }
}
