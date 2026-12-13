<?php

namespace App\PartnerReports;

use RuntimeException;

class StaleReportFile extends RuntimeException
{
    public function __construct(public readonly ImportResult $result)
    {
        parent::__construct('These rows were imported before and the stored report has changed since. Nothing was changed.');
    }
}
