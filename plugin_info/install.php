<?php

require_once __DIR__ . '/../core/class/kraken.class.php';

function kraken_install(): void
{
    kraken::stopAnnualTaxReportJobs();
}

function kraken_update(): void
{
    kraken::stopAnnualTaxReportJobs();
}

function kraken_remove(): void
{
    kraken::stopAnnualTaxReportJobs();
}
