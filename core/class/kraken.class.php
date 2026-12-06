<?php

use Jeedom\Kraken\Api;

require_once __DIR__ . '/krakenApi.class.php';

class kraken extends eqLogic
{
    private const BALANCE_PREFIX = 'balance:';
    private const CREDENTIALS = 'walletCredentials';

    public static function cron5()
    {
        foreach (self::byType('kraken', true) as $wallet) {
            $credentials = $wallet->getConfiguration(self::CREDENTIALS);
            if ($credentials === '' || (is_string($credentials)
                && $wallet->getStatus('krakenRejectedCredentials') === hash('sha256', $credentials))) {
                continue;
            }
            try {
                $wallet->refresh();
            } catch (Exception $e) {
                log::add('kraken', 'error', $wallet->getHumanName() . ' : ' . $e->getMessage());
            }
        }
    }

    public function preSave()
    {
        $apiKey = $this->getConfiguration('newApiKey');
        $apiSecret = $this->getConfiguration('newApiSecret');
        // Ne jamais conserver les champs de saisie : Jeedom sérialise la configuration de l’équipement.
        $this->setConfiguration('newApiKey', null);
        $this->setConfiguration('newApiSecret', null);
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
    }

    public function refresh(): void
    {
        if (!$this->getIsEnable()) {
            throw new RuntimeException(__('Activez l’équipement avant de l’actualiser.', __FILE__));
        }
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
            if (!rewind($handle) || fwrite($handle, $nonce) !== strlen($nonce) || !fflush($handle)) {
                throw new RuntimeException(__('Impossible de sauvegarder le nonce Kraken.', __FILE__));
            }

            try {
                $balances = Api::getBalances($credentials[0], $credentials[1], $nonce);
            } catch (RuntimeException $e) {
                if ($e->getCode() === Api::INVALID_CREDENTIALS) {
                    $this->setStatus('krakenRejectedCredentials', hash('sha256', $encrypted));
                }
                throw $e;
            }
            $this->updateBalances($balances);
            $this->setStatus('krakenRejectedCredentials', '');
        } finally {
            fclose($handle);
        }
    }

    private function updateBalances(array $balances): void
    {
        $existingBalances = [];
        foreach ($this->getCmd('info') as $cmd) {
            $logicalId = $cmd->getLogicalId();
            if (strpos($logicalId, self::BALANCE_PREFIX) === 0) {
                $existingBalances[substr($logicalId, strlen(self::BALANCE_PREFIX))] = $cmd;
            }
        }

        foreach ($balances as $asset => $amount) {
            $cmd = $existingBalances[$asset] ?? $this->ensureCommand(
                self::BALANCE_PREFIX . $asset,
                __('Solde', __FILE__) . ' ' . $asset,
                'info',
                'numeric',
                (string) $asset
            );
            $this->checkAndUpdateCmd($cmd, $amount);
            unset($existingBalances[$asset]);
        }
        foreach ($existingBalances as $cmd) {
            $this->checkAndUpdateCmd($cmd, '0');
        }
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
        $cmd->setIsHistorized(0);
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
