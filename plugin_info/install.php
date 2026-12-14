<?php

require_once __DIR__ . '/../core/class/kraken.class.php';

function kraken_update(): void
{
    foreach (cron::searchClassAndFunction('kraken', 'runAnnualTaxReportJob') as $task) {
        if (!$task->remove()) {
            throw new RuntimeException(__('Impossible de supprimer une ancienne tâche de bilan fiscal Kraken.', __FILE__));
        }
    }

    foreach (kraken::byType('kraken') as $equipment) {
        if ($equipment->getConfiguration('equipmentType') === 'taxReport' && !$equipment->remove()) {
            throw new RuntimeException(__('Impossible de supprimer un ancien équipement de bilan fiscal Kraken.', __FILE__));
        }
    }
}
