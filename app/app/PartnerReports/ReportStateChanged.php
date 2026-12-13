<?php

namespace App\PartnerReports;

use RuntimeException;

class ReportStateChanged extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The report changed since the preview. Preview again.');
    }
}
