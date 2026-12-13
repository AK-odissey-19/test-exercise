<?php

namespace App\PartnerReports;

use RuntimeException;

class StaleReportFile extends RuntimeException
{
    public function __construct(public readonly ImportResult $result)
    {
        parent::__construct('This file would bring back rows of a day that were imported before and have since been replaced. Nothing was changed.');
    }
}
