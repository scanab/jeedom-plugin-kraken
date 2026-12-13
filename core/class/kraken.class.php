<?php

use Jeedom\Kraken\Api;
use Jeedom\Kraken\Market;
use Jeedom\Kraken\TaxReport;

require_once __DIR__ . '/krakenApi.class.php';
require_once __DIR__ . '/krakenMarket.class.php';

class kraken extends eqLogic
{
    public const BALANCE_PREFIX = 'balance:';
    public const VALUE_PREFIX = 'valuation:';
    public const ALLOCATION_PREFIX = 'allocation:';
    public const PRICE_PREFIX = 'price:';
    public const TAX_HISTORY_PREFIX = 'tax_history:';
    public const VALUATION_TOTAL = 'valuation_total';

    private const CREDENTIALS = 'walletCredentials';
    private const DEFAULT_REFRESH_SCHEDULE = '* * * * *';
    private const TAX_REPORT_TIMEOUT = 900;

    public static function cron(): void
    {
        $now = new DateTimeImmutable();
        $snapshots = [];
        foreach (self::byType('kraken', true) as $equipment) {
            try {
                if (!$equipment->isRefreshDue($now)) {
                    continue;
                }
                if ($equipment->isPriceTracker()) {
                    $equipment->refreshPrices();
                    continue;
                }
                if ($equipment->isTaxReport()) {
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
            } catch (krakenRefreshDeferred $e) {
                continue;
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

    public function isPriceTracker(): bool
    {
        return $this->getConfiguration('equipmentType') === 'prices';
    }

    public function isTaxReport(): bool
    {
        return $this->getConfiguration('equipmentType') === 'taxReport';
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
        $replace['#calledFrom#'] = 'eqLogic';
        $replace['#eqLogic_class#'] = 'eqLogic_layout_default';
        $replace['#class#'] = trim(($replace['#class#'] ?? '') . ' kraken-allocation-widget');
        $replace['#cmd#'] = $this->renderAllocationPie(
            '.eqLogic[data-eqLogic_uid="' . $replace['#uid#'] . '"] .kraken-allocation-chart',
            $_version
        );
        return $this->postToHtml($_version, template_replace($replace, getTemplate('core', $_version, 'eqLogic')));
    }

    public function renderAllocationPie(string $selector, string $version = 'dashboard'): string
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
            $visible = (bool) $cmd->getIsVisible();
            $point = [
                'name' => substr($logicalId, strlen(self::ALLOCATION_PREFIX)),
                'y' => $share,
                'showInLegend' => $visible,
            ];
            if (!$visible) {
                $point['color'] = 'rgba(127,127,127,0.35)';
            } elseif ($cmd->getIsHistorized() == 1) {
                $point['historyCmdId'] = (int) $cmd->getId();
            }
            $points[] = $point;
        }
        if ($points === []) {
            return '<p class="kraken-allocation-pie">' . __('Aucune part positive à afficher.', __FILE__) . '</p>';
        }

        usort($points, static function (array $left, array $right): int {
            return $right['y'] <=> $left['y'];
        });

        $template = getTemplate('core', 'dashboard', 'allocationPie', 'kraken');
        if ($template === '') {
            throw new RuntimeException(__('Template du graphique de répartition introuvable.', __FILE__));
        }

        return template_replace([
            '#chartLabel#' => htmlspecialchars(__('Répartition des actifs du portefeuille.', __FILE__), ENT_QUOTES, 'UTF-8'),
            '#chartConfig#' => json_encode([
                'selector' => $selector,
                'points' => $points,
                'seriesName' => __('Répartition', __FILE__),
                'mobile' => $version === 'mobile',
                'historyTitle' => __('Historique', __FILE__),
                'unavailableMessage' => __('Graphique indisponible : Highcharts est introuvable.', __FILE__),
            ], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
        ], $template);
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
        if (!in_array($this->getConfiguration('equipmentType'), ['wallet', 'valuation', 'allocation', 'prices', 'taxReport'], true)) {
            throw new RuntimeException(__('Sélectionnez un type d’équipement Kraken.', __FILE__));
        }
        if ($this->isTaxReport()) {
            if ($this->getConfiguration(self::CREDENTIALS) !== ''
                || $this->getConfiguration('valuationId') !== '' || $this->getConfiguration('priceCurrency') !== '') {
                throw new RuntimeException(__('Créez un équipement distinct pour le bilan fiscal.', __FILE__));
            }
            $this->getSourceWallet();
            return;
        }
        if ($this->isPriceTracker()) {
            if ($this->getConfiguration(self::CREDENTIALS) !== ''
                || $this->getConfiguration('walletId') !== '' || $this->getConfiguration('valuationId') !== '') {
                throw new RuntimeException(__('Créez un équipement distinct pour le suivi des cours.', __FILE__));
            }
            $this->getPriceCurrency();
            return;
        }
        if ($this->getConfiguration('priceCurrency') !== '') {
            throw new RuntimeException(__('Le type de cet équipement Kraken ne peut pas être modifié.', __FILE__));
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
        if (!$this->isTaxReport()) {
            $this->ensureCommand('refresh', __('Actualiser', __FILE__), 'action', 'other');
            $this->ensureCommand('last_refresh', __('Dernière actualisation réussie', __FILE__), 'info', 'string');
        }
        if ($this->isValuation()) {
            $this->ensureCommand('unpriced_assets', __('Actifs sans cours', __FILE__), 'info', 'string');
        }
        if ($this->isTaxReport()) {
            $this->ensureCommand('recalculate_tax_report', __('Recalculer le bilan fiscal', __FILE__), 'action', 'other');
            $this->ensureCommand(self::TAX_HISTORY_PREFIX . 'portfolio_value', __('Valeur du portefeuille', __FILE__), 'info', 'numeric', 'EUR');
        }
    }

    public function postAjax(): void
    {
        $hasAssetValues = $this->isValuation() || $this->isAllocation();
        $refreshed = false;
        if ($this->getIsEnable() && ($hasAssetValues || $this->isPriceTracker() || $this->getConfiguration(self::CREDENTIALS) !== '')) {
            try {
                $this->refresh();
                $refreshed = true;
            } catch (RuntimeException $e) {
                $message = __('Équipement sauvegardé, mais l’actualisation a échoué :', __FILE__) . ' ' . $e->getMessage();
                if (!($e instanceof krakenRefreshDeferred)) {
                    log::add('kraken', 'error', $this->getHumanName() . ' : ' . $message);
                }
                throw new RuntimeException($message, 0, $e);
            }
        }
        if ($hasAssetValues && !$refreshed) {
            $this->sortAssetCommandsIfEnabled($this->isValuation() ? self::VALUE_PREFIX : self::ALLOCATION_PREFIX);
        }
    }

    private function sortAssetCommandsIfEnabled(string $prefix): void
    {
        if ($this->getConfiguration('sortAssetCommandsAtSave') == 1) {
            $this->sortAssetCommands($prefix);
        }
    }

    private function sortAssetCommands(string $prefix): void
    {
        $commands = [];
        $values = [];
        $lastRefresh = null;
        foreach ($this->getCmd() as $cmd) {
            $logicalId = $cmd->getLogicalId();
            if ($logicalId === 'last_refresh') {
                $lastRefresh = $cmd;
                continue;
            }
            if ($cmd->getType() === 'info' && $cmd->getSubType() === 'numeric' && strpos($logicalId, $prefix) === 0) {
                $value = $cmd->getCache('value');
                $values[count($commands)] = is_numeric($value) ? (float) $value : -INF;
            }
            $commands[] = $cmd;
        }
        $slots = array_keys($values);
        $sortedSlots = $slots;
        usort($sortedSlots, static function (int $left, int $right) use ($values): int {
            return ($values[$right] <=> $values[$left]) ?: ($left <=> $right);
        });
        $sorted = $commands;
        foreach ($slots as $index => $slot) {
            $sorted[$slot] = $commands[$sortedSlots[$index]];
        }
        if ($lastRefresh !== null) {
            $sorted[] = $lastRefresh;
        }
        foreach ($sorted as $order => $cmd) {
            if ((int) $cmd->getOrder() !== $order) {
                $cmd->setOrder($order);
                $cmd->save();
            }
        }
    }

    public function refresh(): void
    {
        if (!$this->getIsEnable()) {
            throw new RuntimeException(__('Activez l’équipement avant de l’actualiser.', __FILE__));
        }
        if ($this->isPriceTracker()) {
            $this->refreshPrices();
        } elseif ($this->isAllocation()) {
            $this->refreshAllocation($this->getSourceValuation()->getSourceWallet()->refreshWallet(true));
        } elseif ($this->isValuation()) {
            $this->getValuationCurrency();
            $source = $this->getSourceWallet();
            $source->refreshWallet();
            $this->refreshValuation($source->refreshWallet(true));
        } elseif ($this->isWallet()) {
            $this->refreshWallet();
        } elseif ($this->isTaxReport()) {
            throw new RuntimeException(__('Utilisez la commande « Recalculer le bilan fiscal » pour lancer un calcul explicite.', __FILE__));
        } else {
            throw new RuntimeException(__('Sélectionnez un type d’équipement Kraken.', __FILE__));
        }
    }

    private function getSourceValuation(): self
    {
        $id = $this->getConfiguration('valuationId');
        $source = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false ? self::byId($id) : null;
        if (!$source instanceof self || !$source->isValuation() || $source->getId() == $this->getId() || !$source->getIsEnable()) {
            throw new krakenRefreshDeferred(__('Sélectionnez un équipement de valorisation source actif.', __FILE__));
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
        $this->sortAssetCommandsIfEnabled(self::ALLOCATION_PREFIX);
        if ($changed && $this->hasAllocationPie()) {
            $this->refreshWidget();
        }
    }

    private function getSourceWallet(): self
    {
        $id = $this->isTaxReport() ? $this->getConfiguration('taxWalletId') : $this->getConfiguration('walletId');
        return self::findSourceWallet($id, $this->getId());
    }

    private static function findSourceWallet($id, $excludedId = null, bool $requireRead = false): self
    {
        $source = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false ? self::byId($id) : null;
        if ($requireRead && (!$source instanceof self || !$source->hasRight('r'))) {
            throw new RuntimeException(__('Portefeuille Kraken inaccessible.', __FILE__), 401);
        }
        if (!$source instanceof self || !$source->isWallet() || ($excludedId !== null && $source->getId() == $excludedId)) {
            throw new krakenRefreshDeferred(__('Sélectionnez un portefeuille Kraken source, différent de cet équipement.', __FILE__));
        }
        if (!$source->getIsEnable()) {
            throw new krakenRefreshDeferred(__('Le portefeuille Kraken source doit être activé.', __FILE__));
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

    public static function getMarketCurrencies($currency): array
    {
        $symbols = $currency === '' ? Market::marketCurrencies()
            : array_map('strval', array_keys(Market::marketPrices(self::requireCurrency($currency))));
        sort($symbols, SORT_STRING);
        return $symbols;
    }

    public function getPriceCurrency(): string
    {
        return self::requireCurrency($this->getConfiguration('priceCurrency'));
    }

    private function getValuationCurrency(): string
    {
        return self::requireCurrency($this->getConfiguration('quoteCurrency'));
    }

    private static function requireCurrency($currency): string
    {
        if (!is_string($currency) || !preg_match('/\A[A-Za-z0-9._-]{1,32}\z/', $currency)) {
            throw new RuntimeException(__('Sélectionnez une unité de valorisation valide.', __FILE__));
        }
        return $currency;
    }

    private function refreshPrices(): void
    {
        $commands = array_filter($this->getCmd('info'), static function (krakenCmd $cmd): bool {
            return strpos((string) $cmd->getLogicalId(), self::PRICE_PREFIX) === 0;
        });
        if ($commands === []) {
            return;
        }

        $currency = $this->getPriceCurrency();
        $prices = Market::marketPrices($currency);
        $missing = [];
        foreach ($commands as $cmd) {
            $asset = substr($cmd->getLogicalId(), strlen(self::PRICE_PREFIX));
            if (!isset($prices[$asset])) {
                $missing[] = $asset;
                continue;
            }
            $this->updateAssetCommand($cmd, $prices[$asset], $currency);
        }
        if ($missing !== []) {
            throw new RuntimeException(__('Cours Kraken indisponibles pour :', __FILE__) . ' ' . implode(', ', $missing));
        }
        $this->updateRefreshDate();
    }

    public static function getAnnualTaxReport($walletId, bool $exclusive): array
    {
        return self::computeAnnualTaxReport(self::findSourceWallet($walletId, null, true), $exclusive);
    }

    public static function getSavedTaxReport($taxReportEquipmentId): ?array
    {
        $equipment = filter_var($taxReportEquipmentId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false
            ? self::byId($taxReportEquipmentId) : null;
        if (!$equipment instanceof self || !$equipment->isTaxReport() || !$equipment->hasRight('r')) {
            throw new RuntimeException(__('Équipement de bilan fiscal inaccessible.', __FILE__), 401);
        }
        $walletId = $equipment->getConfiguration('taxWalletId');
        $wallet = filter_var($walletId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false
            ? self::byId($walletId) : null;
        if (!$wallet instanceof self || !$wallet->isWallet() || !$wallet->hasRight('r')) {
            throw new RuntimeException(__('Portefeuille source du bilan fiscal inaccessible.', __FILE__), 401);
        }
        $snapshot = $equipment->getConfiguration('taxReportSnapshot');
        if ($snapshot === null || $snapshot === '') {
            return null;
        }
        if (!is_string($snapshot)) {
            throw new RuntimeException(__('Le bilan fiscal enregistré est illisible. Lancez un recalcul explicite.', __FILE__));
        }
        $report = json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($report) || !is_string($report['asOf'] ?? null) || !is_array($report['years'] ?? null)) {
            throw new RuntimeException(__('Le bilan fiscal enregistré est illisible. Lancez un recalcul explicite.', __FILE__));
        }
        return $report;
    }

    public static function startTaxReportEquipmentJob($taxReportEquipmentId): array
    {
        $equipment = filter_var($taxReportEquipmentId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false
            ? self::byId($taxReportEquipmentId) : null;
        if (!$equipment instanceof self || !$equipment->isTaxReport() || !$equipment->hasRight('r')
            || !$equipment->getIsEnable()) {
            throw new RuntimeException(__('Équipement de bilan fiscal inaccessible ou désactivé.', __FILE__), 401);
        }
        return self::startAnnualTaxReportJob($equipment->getConfiguration('taxWalletId'), false, $equipment->getId());
    }

    public static function startAnnualTaxReportJob($walletId, bool $exclusive, $taxReportEquipmentId = null): array
    {
        $wallet = self::findSourceWallet($walletId, null, true);
        $taxReportEquipment = null;
        if ($taxReportEquipmentId !== null) {
            $taxReportEquipment = filter_var($taxReportEquipmentId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false
                ? self::byId($taxReportEquipmentId) : null;
            if (!$taxReportEquipment instanceof self || !$taxReportEquipment->isTaxReport()
                || !$taxReportEquipment->getIsEnable()
                || (int) $taxReportEquipment->getConfiguration('taxWalletId') !== (int) $wallet->getId()) {
                throw new RuntimeException(__('Équipement de bilan fiscal invalide ou associé à un autre portefeuille.', __FILE__));
            }
            $exclusive = $taxReportEquipment->getConfiguration('taxScopeConfirmed') == 1;
        }
        [$job, $task] = self::withTaxReportJobLock($wallet->getId(), static function (string $key) use ($wallet, $exclusive, $taxReportEquipment): array {
            $job = cache::byKey($key)->getValue(null);
            if (is_array($job)) {
                $job = self::expireTaxReportJob($key, $job);
            }
            if (is_array($job) && in_array($job['status'], ['pending', 'running'], true)) {
                if ($job['exclusive'] !== $exclusive) {
                    throw new RuntimeException(__('Un bilan est en cours avec une autre confirmation du périmètre fiscal. Attendez sa fin ou utilisez les mêmes paramètres pour le suivre.', __FILE__));
                }
                if (($job['taxReportEquipmentId'] ?? null) !== ($taxReportEquipment === null ? null : (int) $taxReportEquipment->getId())) {
                    throw new RuntimeException(__('Un autre calcul est déjà en cours pour ce portefeuille. Attendez sa fin avant de lancer ou d’enregistrer un autre bilan.', __FILE__));
                }
                log::add('kraken', 'debug', __('Bilan fiscal : la demande rejoint le calcul en arrière-plan, sans le redémarrer.', __FILE__));
                return [$job, null];
            }
            if (config::byKey('enableCron', 'core', 1) == 0) {
                throw new RuntimeException(__('Activez les tâches cron Jeedom pour calculer le bilan fiscal en arrière-plan.', __FILE__));
            }
            $job = [
                'jobId' => bin2hex(random_bytes(16)),
                'exclusive' => $exclusive,
                'taxReportEquipmentId' => $taxReportEquipment === null ? null : (int) $taxReportEquipment->getId(),
                'status' => 'pending',
                'startedAt' => time(),
            ];
            $task = new cron();
            try {
                self::saveTaxReportJob($key, $job);
                $task->setClass('kraken');
                $task->setFunction('runAnnualTaxReportJob');
                $task->setOption(['walletId' => $wallet->getId(), 'jobId' => $job['jobId'],
                    'taxReportEquipmentId' => $job['taxReportEquipmentId']]);
                $task->setEnable(1);
                $task->setOnce(1);
                $task->setTimeout((int) ceil(self::TAX_REPORT_TIMEOUT / 60) + 1);
                $task->setSchedule(cron::convertDateToCron(time() + 60));
                $task->save();
            } catch (Throwable $e) {
                $job['status'] = 'error';
                $job['error'] = $e->getMessage();
                self::saveTaxReportJob($key, $job);
                if ($task->getId() !== null) {
                    $task->remove(false);
                }
                throw $e;
            }
            return [$job, $task];
        });
        if ($task !== null) {
            try {
                log::add('kraken', 'debug', sprintf(
                    __('Bilan fiscal : lancement de la tâche Jeedom #%d en arrière-plan.', __FILE__),
                    $task->getId()
                ));
                $task->run();
            } catch (Throwable $e) {
                $job['status'] = 'error';
                $job['error'] = $e->getMessage();
                self::withTaxReportJobLock($wallet->getId(), static function (string $key) use ($job): void {
                    $current = cache::byKey($key)->getValue(null);
                    if (is_array($current) && $current['jobId'] === $job['jobId']) {
                        self::saveTaxReportJob($key, $job);
                    }
                });
                $task->remove(false);
                throw $e;
            }
        }
        return $job;
    }

    public static function getAnnualTaxReportJob($walletId, string $jobId, bool $exclusive): ?array
    {
        $wallet = self::findSourceWallet($walletId, null, true);
        return self::withTaxReportJobLock($wallet->getId(), static function (string $key) use ($jobId, $exclusive): ?array {
            $job = cache::byKey($key)->getValue(null);
            if ($jobId === '') {
                if (!is_array($job)) {
                    return null;
                }
                $job = self::expireTaxReportJob($key, $job);
                if (!in_array($job['status'], ['pending', 'running'], true)) {
                    return null;
                }
                $fields = ['jobId', 'exclusive', 'status'];
                $fields[] = 'taxReportEquipmentId';
                if ($job['exclusive'] === $exclusive) {
                    $fields[] = 'progress';
                }
                return array_intersect_key($job, array_flip($fields));
            }
            if (!is_array($job) || $job['jobId'] !== $jobId || $job['exclusive'] !== $exclusive) {
                throw new RuntimeException(__('Ce bilan fiscal n’est plus disponible. Relancez une demande depuis le panneau.', __FILE__), 410);
            }
            return self::expireTaxReportJob($key, $job);
        });
    }

    public static function stopAnnualTaxReportJobs(): void
    {
        foreach (cron::searchClassAndFunction('kraken', 'runAnnualTaxReportJob') as $task) {
            log::add('kraken', 'debug', sprintf(
                __('Bilan fiscal : arrêt et suppression de la tâche Jeedom #%d lors du changement d’état du plugin.', __FILE__),
                $task->getId()
            ));
            $task->remove();
        }
        foreach (self::byType('kraken') as $wallet) {
            if (!$wallet->isWallet()) {
                continue;
            }
            self::withTaxReportJobLock($wallet->getId(), static function (string $key): void {
                $job = cache::byKey($key)->getValue(null);
                if (!is_array($job) || !in_array($job['status'], ['pending', 'running'], true)) {
                    return;
                }
                $job['status'] = 'error';
                $job['error'] = __('Le calcul fiscal a été arrêté lors de l’activation, de la mise à jour ou de la désactivation du plugin. Relancez le bilan.', __FILE__);
                self::saveTaxReportJob($key, $job);
            });
        }
    }

    public static function runAnnualTaxReportJob(array $options): void
    {
        $walletId = $options['walletId'] ?? null;
        if (filter_var($walletId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
            || !is_string($options['jobId'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $options['jobId'])) {
            throw new RuntimeException(__('Paramètres de tâche fiscale Kraken invalides.', __FILE__));
        }
        $job = self::withTaxReportJobLock($walletId, static function (string $key) use ($options): ?array {
            $job = cache::byKey($key)->getValue(null);
            if (!is_array($job) || $job['jobId'] !== $options['jobId'] || $job['status'] !== 'pending') {
                log::add('kraken', 'debug', __('Bilan fiscal : tâche obsolète ou déjà prise en charge, aucun nouveau calcul.', __FILE__));
                return null;
            }
            $job['status'] = 'running';
            $job['startedAt'] = time();
            self::saveTaxReportJob($key, $job);
            return $job;
        });
        if ($job === null) {
            return;
        }
        try {
            $onProgress = static function (string $message) use ($walletId, $job): void {
                self::withTaxReportJobLock($walletId, static function (string $key) use ($job, $message): void {
                    $current = cache::byKey($key)->getValue(null);
                    if (is_array($current) && $current['jobId'] === $job['jobId'] && $current['status'] === 'running') {
                        $current['progress'] = $message;
                        self::saveTaxReportJob($key, $current);
                    }
                });
            };
            $report = self::computeAnnualTaxReport(self::findSourceWallet($walletId), $job['exclusive'], $onProgress,
                ($job['taxReportEquipmentId'] ?? null) !== null);
            if (($job['taxReportEquipmentId'] ?? null) !== null) {
                $equipment = self::byId($job['taxReportEquipmentId']);
                if (!$equipment instanceof self || !$equipment->isTaxReport()
                    || (int) $equipment->getConfiguration('taxWalletId') !== (int) $walletId) {
                    throw new RuntimeException(__('Équipement de bilan fiscal supprimé ou modifié pendant le calcul.', __FILE__));
                }
                $equipment->storeTaxReport($report);
            }
            $job['report'] = $report;
            $job['status'] = 'done';
        } catch (Throwable $e) {
            $job['status'] = 'error';
            $job['error'] = $e->getMessage();
            log::add('kraken', 'error', __('Bilan fiscal : calcul en arrière-plan interrompu. ', __FILE__) . $e->getMessage());
        }
        self::withTaxReportJobLock($walletId, static function (string $key) use ($job): void {
            $current = cache::byKey($key)->getValue(null);
            if (is_array($current) && $current['jobId'] === $job['jobId']) {
                self::saveTaxReportJob($key, $job);
            }
        });
    }

    private static function withTaxReportJobLock($walletId, callable $callback)
    {
        $handle = @fopen(jeedom::getTmpFolder('kraken') . '/tax-job-' . (int) $walletId . '.lock', 'c');
        if ($handle === false) {
            throw new RuntimeException(__('Impossible d’ouvrir le verrou de suivi du bilan fiscal Kraken.', __FILE__));
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException(__('Impossible de verrouiller le suivi du bilan fiscal Kraken.', __FILE__));
            }
            return $callback('kraken::taxReportJob::' . (int) $walletId);
        } finally {
            fclose($handle);
        }
    }

    private static function saveTaxReportJob(string $key, array $job): void
    {
        cache::set($key, $job, 3600);
        if (cache::byKey($key)->getValue(null) !== $job) {
            throw new RuntimeException(__('Impossible de conserver le suivi du bilan fiscal dans le cache Jeedom.', __FILE__));
        }
    }

    private function storeTaxReport(array $report): void
    {
        $snapshot = json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $asOf = self::taxArchiveDate($report['asOf']);
        $points = [];
        $assets = [];
        foreach (array_reverse($report['years']) as $year) {
            foreach ($year['sales'] as $sale) {
                $points[self::taxArchiveDate($sale['date'])] = [$sale['walletValue'], $sale['composition']];
                $assets += $sale['composition'] ?? [];
            }
            $date = $year['provisional'] ? $asOf : sprintf('%04d-12-31 23:59:59', $year['year']);
            $points[$date] = [$year['value'], $year['composition']];
            $assets += $year['composition'] ?? [];
        }
        $valueId = self::TAX_HISTORY_PREFIX . 'portfolio_value';
        $quantityPrefix = self::TAX_HISTORY_PREFIX . 'quantity:';
        $valueCmd = $this->ensureCommand($valueId, __('Valeur du portefeuille', __FILE__), 'info', 'numeric', 'EUR');
        $quantities = [];
        $obsolete = [];
        foreach (['year_end_value', 'year_end_basis', 'year_end_proceeds', 'year_end_gain',
            'sale_portfolio', 'sale_proceeds', 'sale_basis', 'sale_recovered', 'sale_gain'] as $metric) {
            $cmd = $this->getCmd('info', self::TAX_HISTORY_PREFIX . $metric);
            if ($cmd instanceof krakenCmd) {
                $obsolete[] = $cmd;
            }
        }
        $status = $this->getCmd('info', 'tax_report_status');
        if ($status instanceof krakenCmd) {
            $obsolete[] = $status;
        }
        foreach ($this->getCmd('info') as $cmd) {
            if ($cmd instanceof krakenCmd && strpos($cmd->getLogicalId(), $quantityPrefix) === 0) {
                $assets += [substr($cmd->getLogicalId(), strlen($quantityPrefix)) => 0.0];
            }
        }
        ksort($assets, SORT_STRING);
        foreach (array_keys($assets) as $asset) {
            $quantities[$asset] = $this->ensureCommand($quantityPrefix . $asset, sprintf(__('Quantité %s', __FILE__), $asset),
                'info', 'numeric', (string) $asset);
        }

        DB::beginTransaction();
        try {
            foreach (array_merge([$valueCmd], array_values($quantities)) as $cmd) {
                if ($cmd->getIsHistorized() == 1) {
                    history::removes($cmd->getId());
                }
            }
            foreach ($points as $date => [$value, $composition]) {
                self::recordTaxHistory($valueCmd, $value, $date);
                if ($composition !== null) {
                    foreach ($quantities as $asset => $cmd) {
                        self::recordTaxHistory($cmd, $composition[$asset] ?? 0.0, $date);
                    }
                }
            }
            $this->setConfiguration('taxReportSnapshot', $snapshot);
            $this->save();
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        foreach ($obsolete as $cmd) {
            $cmd->remove();
        }

        [$value, $composition] = $points[$asOf];
        $valueCmd->setCache(['value' => $value ?? '', 'collectDate' => $asOf, 'valueDate' => $asOf]);
        foreach ($quantities as $asset => $cmd) {
            $cmd->setCache(['value' => $composition === null ? '' : ($composition[$asset] ?? 0.0),
                'collectDate' => $asOf, 'valueDate' => $asOf]);
        }
    }

    private static function taxArchiveDate(string $date): string
    {
        $time = DateTimeImmutable::createFromFormat('!d/m/Y H:i:s', $date, new DateTimeZone('Europe/Paris'));
        if (!$time || $time->format('d/m/Y H:i:s') !== $date) {
            throw new RuntimeException(__('Date de bilan fiscal invalide : résultat non enregistré.', __FILE__));
        }
        return $time->format('Y-m-d H:i:s');
    }

    private static function recordTaxHistory(krakenCmd $cmd, ?float $value, string $date): void
    {
        if ($value === null || $cmd->getIsHistorized() != 1) {
            return;
        }
        DB::Prepare('REPLACE INTO historyArch (cmd_id, `datetime`, `value`) VALUES (:cmd_id, :datetime, :value)',
            ['cmd_id' => $cmd->getId(), 'datetime' => $date, 'value' => json_encode($value, JSON_THROW_ON_ERROR)]);
    }

    private static function expireTaxReportJob(string $key, array $job): array
    {
        $timeout = $job['status'] === 'pending' ? 120 : self::TAX_REPORT_TIMEOUT + 60;
        if (in_array($job['status'], ['pending', 'running'], true) && time() - $job['startedAt'] > $timeout) {
            $job['error'] = $job['status'] === 'pending'
                ? __('La tâche de bilan fiscal n’a pas démarré. Vérifiez les tâches cron et le journal cron_execution dans Jeedom.', __FILE__)
                : __('Le calcul fiscal en arrière-plan a dépassé son délai ou a été interrompu. Consultez le journal Kraken.', __FILE__);
            $job['status'] = 'error';
            self::saveTaxReportJob($key, $job);
            log::add('kraken', 'error', $job['error']);
        }
        return $job;
    }

    private static function computeAnnualTaxReport(self $wallet, bool $exclusive, ?callable $onProgress = null, bool $archiveValuations = false): array
    {
        $handle = @fopen(jeedom::getTmpFolder('kraken') . '/tax-report-' . (int) $wallet->getId() . '.lock', 'c');
        if ($handle === false) {
            throw new RuntimeException(__('Impossible d’ouvrir le verrou du bilan fiscal Kraken.', __FILE__));
        }
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                if ($wouldBlock) {
                    log::add('kraken', 'debug', __('Bilan fiscal : nouvelle demande refusée, un calcul est déjà en cours pour ce portefeuille.', __FILE__));
                    throw new RuntimeException(__('Un bilan fiscal est déjà en cours pour ce portefeuille. Cette demande ne relance pas le calcul.', __FILE__));
                }
                throw new RuntimeException(__('Impossible de verrouiller le bilan fiscal Kraken.', __FILE__));
            }
            return self::calculateAnnualTaxReport($wallet, $exclusive, $onProgress, $archiveValuations);
        } finally {
            fclose($handle);
        }
    }

    private static function calculateAnnualTaxReport(self $wallet, bool $exclusive, ?callable $onProgress, bool $archiveValuations): array
    {
        require_once __DIR__ . '/krakenTaxReport.class.php';

        $asOf = new DateTimeImmutable();
        $startedAt = microtime(true);
        $deadline = $startedAt + self::TAX_REPORT_TIMEOUT;
        $ledger = [];
        $cursors = [];
        $cursor = null;
        $pageNumber = 0;
        $publishProgress = static function (string $message) use ($onProgress): void {
            log::add('kraken', 'debug', $message);
            if ($onProgress !== null) {
                $onProgress($message);
            }
        };
        $publishProgress(__('Bilan fiscal : début de la lecture du registre Kraken.', __FILE__));
        do {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException(__('La lecture complète du registre Kraken a dépassé quinze minutes. Aucun bilan partiel n’est affiché ; relancez le calcul plus tard.', __FILE__));
            }
            if ($ledger !== []) {
                usleep(6200000);
            }
            $attempt = 0;
            $busyAttempts = 0;
            while (true) {
                try {
                    [$page, $cursor] = $wallet->withPrivateApi(static function (string $key, string $secret, string $nonce) use ($cursor): array {
                        return Api::getLedgerPage($key, $secret, $nonce, $cursor);
                    });
                    break;
                } catch (krakenRefreshDeferred $e) {
                    $delay = 2 ** $busyAttempts++;
                    if ($busyAttempts > 4 || microtime(true) + $delay >= $deadline) {
                        throw $e;
                    }
                    $publishProgress(sprintf(
                        __('Bilan fiscal : actualisation Kraken en cours, nouvelle tentative de la page %d dans %d s.', __FILE__),
                        $pageNumber + 1,
                        $delay
                    ));
                    sleep($delay);
                } catch (RuntimeException $e) {
                    if ($e->getCode() !== Api::RATE_LIMITED) {
                        throw $e;
                    }
                    if ($attempt >= 2) {
                        throw new RuntimeException(__('La limite de requêtes Kraken persiste après plusieurs tentatives. Attendez avant de relancer le calcul ; aucun bilan partiel n’est affiché.', __FILE__), 0, $e);
                    }
                    $delay = 12 * (2 ** $attempt++);
                    $publishProgress(sprintf(
                        __('Bilan fiscal : limite Kraken sur le registre, nouvelle tentative de la page %d dans %d s.', __FILE__),
                        $pageNumber + 1,
                        $delay
                    ));
                    sleep($delay);
                    if (microtime(true) >= $deadline) {
                        throw new RuntimeException(__('Kraken a maintenu la limite de requêtes. Relancez le calcul plus tard ; aucun bilan partiel n’est affiché.', __FILE__), 0, $e);
                    }
                }
            }
            if (array_intersect_key($ledger, $page) !== [] || ($cursor !== null && isset($cursors[$cursor]))) {
                throw new RuntimeException(__('La pagination du registre Kraken se répète. Aucun bilan partiel n’est affiché.', __FILE__));
            }
            $ledger += $page;
            $publishProgress(sprintf(
                __('Bilan fiscal : page %d lue, écritures cumulées : %d.', __FILE__),
                ++$pageNumber,
                count($ledger)
            ));
            if ($cursor !== null) {
                $cursors[$cursor] = true;
            }
        } while ($cursor !== null);

        $publishProgress(sprintf(
            __('Bilan fiscal : registre complet (pages lues : %d, écritures : %d). Début du calcul annuel et des valorisations.', __FILE__),
            $pageNumber,
            count($ledger)
        ));
        $marginTrades = [];
        $tradePairAssets = [];
        foreach ($ledger as $entry) {
            if (is_object($entry) && (($entry->type ?? null) === 'margin'
                || in_array($entry->subtype ?? null, ['margin', 'trademargin'], true))) {
                $publishProgress(__('Bilan fiscal : opérations sur marge détectées ; lecture de l’historique des transactions nécessaire.', __FILE__));
                [$marginTrades, $tradePairAssets] = self::loadMarginTradeHistory($wallet, $deadline, $publishProgress);
                break;
            }
        }
        $pairs = null;
        $chartQuoteYears = [];
        $quotesChecked = 0;
        $quotesMissing = 0;
        $report = TaxReport::summarize($ledger, $asOf, $exclusive, static function (string $asset, float $time, bool $indicative = false) use (&$pairs, &$chartQuoteYears, &$quotesChecked, &$quotesMissing, $deadline, $publishProgress): ?float {
            $pairs = $pairs ?? Api::getEuroPairs();
            if ($indicative) {
                $asset = Market::underlyingAsset($asset);
            }
            $rate = isset($pairs[$asset]) && microtime(true) < $deadline ? Api::getEuroRateAt($pairs[$asset], $time) : null;
            if ($rate === null && $indicative && isset($pairs[$asset])) {
                foreach ([900, 3600, 86400] as $lookback) {
                    if (microtime(true) >= $deadline) {
                        break;
                    }
                    $rate = Api::getEuroRateAt($pairs[$asset], $time, $lookback);
                    if ($rate !== null) {
                        break;
                    }
                }
            }
            if ($rate === null && $indicative && microtime(true) < $deadline) {
                try {
                    $rate = Api::getChartEuroRateAt($asset, $time);
                    if ($rate !== null) {
                        $year = (new DateTimeImmutable('@' . (int) $time))
                            ->setTimezone(new DateTimeZone('Europe/Paris'))
                            ->format('Y');
                        $chartQuoteYears[$year] = true;
                    }
                } catch (RuntimeException $e) {
                    log::add('kraken', 'debug', sprintf(
                        __('Bilan fiscal : graphique historique Kraken indisponible pour %s : %s', __FILE__),
                        $asset,
                        $e->getMessage()
                    ));
                }
            }
            if ($rate === null) {
                $quotesMissing++;
            }
            if (++$quotesChecked === 1 || $quotesChecked % 5 === 0) {
                $quoteYear = (new DateTimeImmutable('@' . (int) $time))
                    ->setTimezone(new DateTimeZone('Europe/Paris'))
                    ->format('Y');
                $publishProgress(sprintf(
                    __('Bilan fiscal : cours vérifiés : %d — actif : %s, année : %s ; sans cours : %d.', __FILE__),
                    $quotesChecked,
                    $asset,
                    $quoteYear,
                    $quotesMissing
                ));
            }
            return $rate;
        }, static function (string $message): void {
            log::add('kraken', 'debug', $message);
        }, $marginTrades, $tradePairAssets, $archiveValuations);
        foreach ($report['years'] as &$year) {
            if (isset($chartQuoteYears[(string) $year['year']])) {
                $year['valueSource'] = 'chart';
            }
        }
        unset($year);
        log::add('kraken', 'debug', sprintf(
            __('Bilan fiscal : calcul terminé en %.1f s, %d années affichées, %d cours vérifiés dont %d sans cours.', __FILE__),
            microtime(true) - $startedAt,
            count($report['years']),
            $quotesChecked,
            $quotesMissing
        ));
        return $report;
    }

    private static function loadMarginTradeHistory(self $wallet, float $deadline, callable $publishProgress): array
    {
        $trades = [];
        $cursors = [];
        $cursor = null;
        $pageNumber = 0;
        $publishProgress(__('Bilan fiscal : début de la lecture de l’historique des transactions sur marge.', __FILE__));
        do {
            if (microtime(true) + 6.2 >= $deadline) {
                throw new RuntimeException(__('La lecture de l’historique des transactions sur marge a dépassé le délai. Aucun bilan partiel n’est affiché.', __FILE__));
            }
            usleep(6200000);
            $attempt = 0;
            $busyAttempts = 0;
            while (true) {
                try {
                    [$page, $cursor] = $wallet->withPrivateApi(static function (string $key, string $secret, string $nonce) use ($cursor): array {
                        return Api::getMarginTradePage($key, $secret, $nonce, $cursor);
                    });
                    break;
                } catch (krakenRefreshDeferred $e) {
                    $delay = 2 ** $busyAttempts++;
                    if ($busyAttempts > 4 || microtime(true) + $delay >= $deadline) {
                        throw $e;
                    }
                    $publishProgress(sprintf(
                        __('Bilan fiscal : actualisation Kraken en cours, nouvelle tentative de la page %d de l’historique des transactions dans %d s.', __FILE__),
                        $pageNumber + 1,
                        $delay
                    ));
                    sleep($delay);
                } catch (RuntimeException $e) {
                    if ($e->getCode() !== Api::RATE_LIMITED) {
                        throw $e;
                    }
                    if ($attempt >= 2) {
                        throw new RuntimeException(__('La limite de requêtes Kraken persiste sur l’historique des transactions. Aucun bilan partiel n’est affiché.', __FILE__), 0, $e);
                    }
                    $delay = 12 * (2 ** $attempt++);
                    $publishProgress(sprintf(
                        __('Bilan fiscal : limite Kraken sur l’historique des transactions, nouvelle tentative de la page %d dans %d s.', __FILE__),
                        $pageNumber + 1,
                        $delay
                    ));
                    sleep($delay);
                    if (microtime(true) >= $deadline) {
                        throw new RuntimeException(__('Kraken a maintenu la limite de requêtes sur l’historique des transactions. Aucun bilan partiel n’est affiché.', __FILE__), 0, $e);
                    }
                }
            }
            if (array_intersect_key($trades, $page) !== [] || ($cursor !== null && isset($cursors[$cursor]))) {
                throw new RuntimeException(__('La pagination de l’historique des transactions Kraken se répète. Aucun bilan partiel n’est affiché.', __FILE__));
            }
            $trades += $page;
            $publishProgress(sprintf(
                __('Bilan fiscal : page %d de l’historique des transactions lue, exécutions cumulées : %d.', __FILE__),
                ++$pageNumber,
                count($trades)
            ));
            if ($cursor !== null) {
                $cursors[$cursor] = true;
            }
        } while ($cursor !== null);

        if (microtime(true) >= $deadline) {
            throw new RuntimeException(__('Le délai du bilan fiscal est dépassé avant la lecture des marchés Kraken. Aucun bilan partiel n’est affiché.', __FILE__));
        }
        return [$trades, Api::getTradePairAssets()];
    }

    private function refreshWallet(bool $snapshotOnly = false): array
    {
        return $this->withPrivateApi(function (string $key, string $secret, string $nonce) use ($snapshotOnly): array {
            $balances = $snapshotOnly ? Api::getWalletBalances($key, $secret, $nonce) : Api::getBalances($key, $secret, $nonce);
            if (!$snapshotOnly) {
                $this->updateAssetCommands(self::BALANCE_PREFIX, __('Solde', __FILE__), $balances);
                $this->updateRefreshDate();
            }
            return $balances;
        });
    }

    private function withPrivateApi(callable $request): array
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
            if (!flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                if ($wouldBlock) {
                    throw new krakenRefreshDeferred(__('Une actualisation Kraken est déjà en cours. Réessayez dans quelques secondes.', __FILE__));
                }
                throw new RuntimeException(__('Impossible de verrouiller le fichier de nonce Kraken.', __FILE__));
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
                $result = $request($credentials[0], $credentials[1], $nonce);
            } catch (RuntimeException $e) {
                if ($e->getCode() === Api::INVALID_CREDENTIALS) {
                    $this->setStatus('krakenRejectedCredentials', hash('sha256', $encrypted));
                }
                throw $e;
            }
            $this->setStatus('krakenRejectedCredentials', '');
            return $result;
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
            $totalCmd = $this->ensureCommand(self::VALUATION_TOTAL, __('Total', __FILE__), 'info', 'numeric', $currency);
            $this->updateAssetCommand($totalCmd, $total, $currency);
        }
        $this->updateRefreshDate();
        $this->sortAssetCommandsIfEnabled(self::VALUE_PREFIX);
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
        if ($this->isTaxReport() && strpos($logicalId, self::TAX_HISTORY_PREFIX) === 0) {
            $cmd->setConfiguration('historyPurge', 'never');
            $cmd->setConfiguration('historizeMode', 'none');
        }
        $cmd->save();
        return $cmd;
    }
}

class krakenRefreshDeferred extends RuntimeException
{
}

class krakenCmd extends cmd
{
    public function dontRemoveCmd()
    {
        return strpos((string) $this->getLogicalId(), kraken::PRICE_PREFIX) !== 0;
    }

    public function preSave(): void
    {
        $logicalId = (string) $this->getLogicalId();
        if (strpos($logicalId, kraken::PRICE_PREFIX) !== 0) {
            return;
        }
        $equipment = $this->getEqLogic();
        $asset = substr($logicalId, strlen(kraken::PRICE_PREFIX));
        if (!$equipment instanceof kraken || !$equipment->isPriceTracker()
            || $this->getType() !== 'info' || $this->getSubType() !== 'numeric'
            || !preg_match('/\A[A-Za-z0-9._-]{1,32}\z/', $asset)) {
            throw new RuntimeException(__('Commande de cours Kraken invalide.', __FILE__));
        }
        if ($this->getId() == '') {
            $currency = $equipment->getPriceCurrency();
            if (!isset(Market::marketPrices($currency)[$asset])) {
                throw new RuntimeException(__('Cours Kraken indisponibles pour :', __FILE__) . ' ' . $asset);
            }
            $this->setUnite($currency);
        }
    }

    public function execute($_options = [])
    {
        if ($this->getLogicalId() === 'refresh') {
            $this->getEqLogic()->refresh();
        } elseif ($this->getLogicalId() === 'recalculate_tax_report') {
            $equipment = $this->getEqLogic();
            if (!$equipment instanceof kraken || !$equipment->isTaxReport() || !$equipment->getIsEnable()) {
                throw new RuntimeException(__('Activez un équipement de bilan fiscal valide avant le calcul.', __FILE__));
            }
            kraken::startAnnualTaxReportJob($equipment->getConfiguration('taxWalletId'), false, $equipment->getId());
        }
    }
}
