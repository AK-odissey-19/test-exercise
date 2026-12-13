<?php

namespace App\PartnerReports;

use RuntimeException;

class InvalidReportFile extends RuntimeException
{
    /** @param  list<array{line: ?int, message: string}>  $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('The report file is invalid; nothing was changed.'.(
            isset($errors[0]) && $errors[0]['line'] === null ? ' '.$errors[0]['message'] : ''
        ));
    }
}
