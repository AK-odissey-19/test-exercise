<?php

namespace App\PartnerReports;

use Carbon\CarbonImmutable;

/** Reads and validates a whole Northbank Affiliate Report. */
class NorthbankCsv
{
    /** The same limit for the command and the upload; a year of reports is about 1 MB. */
    public const MAX_BYTES = 5 * 1024 * 1024;

    private const HEADER = ['Report Date', 'Tracking ID', 'Sign Ups', 'First Depositors', 'Net Commission (ZAR)'];

    private const TIMEZONE = 'Africa/Johannesburg';

    private const MAX_COUNT = 2147483647; // the integer columns

    // 2^53 - 1: a day's commission stays exact in JSON consumers and its SUM fits the bigint cast.
    private const MAX_MINOR = 9007199254740991;

    private const MAX_ERRORS = 100;

    /**
     * @return array<string, array<array-key, array{int, int, int}>>
     *     day (Y-m-d) => code => [registrations, first deposits, commission in minor units], both levels sorted.
     *     PHP turns a numeric code into an int key: cast keys back to string.
     *
     * @throws InvalidReportFile
     */
    public function parse(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            $this->fail(null, "Cannot read the file: $path");
        }

        if (filesize($path) > self::MAX_BYTES) {
            $this->fail(null, 'The file is larger than 5 MB; split it by days.');
        }

        $file = fopen($path, 'r');

        try {
            return $this->read($file);
        } finally {
            fclose($file);
        }
    }

    /** @param  resource  $file */
    private function read($file): array
    {
        // Skip a UTF-8 byte order mark.
        if (fread($file, 3) !== "\xEF\xBB\xBF") {
            rewind($file);
        }

        if ($this->record($file) !== self::HEADER) {
            $this->fail(1, 'Unexpected header; expected "'.implode(',', self::HEADER).'".');
        }

        $today = CarbonImmutable::now(self::TIMEZONE)->toDateString();
        $days = $firstLines = $totals = $errors = [];
        $line = 1;
        $next = 2;

        while (count($errors) < self::MAX_ERRORS && ($fields = $this->record($file)) !== false) {
            $line = $next;
            // A quoted field may span several lines.
            $next += 1 + substr_count(implode('', $fields), "\n");

            if ($fields === [null]) {
                continue; // blank line
            }

            try {
                [$day, $code, $values] = $this->row($fields, $today);

                if (isset($firstLines[$day][$code])) {
                    throw new \UnexpectedValueException("Tracking ID \"$code\" is repeated for this day (first on line {$firstLines[$day][$code]}).");
                }

                $totals[$day] = ($totals[$day] ?? 0) + abs($values[2]);

                if ($totals[$day] > self::MAX_MINOR) {
                    throw new \UnexpectedValueException('The total commission of this day is too large.');
                }

                $firstLines[$day][$code] = $line;
                $days[$day][$code] = $values;
            } catch (\UnexpectedValueException $e) {
                $errors[] = ['line' => $line, 'message' => $e->getMessage()];
            }
        }

        if ($errors !== []) {
            throw new InvalidReportFile($errors);
        }

        if ($days === []) {
            $this->fail(null, 'The file has no data rows.');
        }

        ksort($days, SORT_STRING);

        foreach ($days as &$codes) {
            ksort($codes, SORT_STRING);
        }

        return $days;
    }

    /** @return array{string, string, array{int, int, int}} */
    private function row(array $fields, string $today): array
    {
        if (count($fields) !== count(self::HEADER)) {
            throw new \UnexpectedValueException('Expected '.count(self::HEADER).' columns, found '.count($fields).'.');
        }

        [$date, $code, $registrations, $firstDeposits, $commission] = $fields;

        if (! preg_match('~^(\d{2})/(\d{2})/(\d{4})\z~', $date, $m) || ! checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            throw new \UnexpectedValueException('Report Date must be a real date as DD/MM/YYYY.');
        }

        $day = "$m[3]-$m[2]-$m[1]";

        if ($day > $today) {
            throw new \UnexpectedValueException('Report Date is in the future ('.self::TIMEZONE.').');
        }

        $code = trim($code);

        // No control or format characters and no space but U+0020: an invisible character would make
        // a look-alike of a mapped code. The u flag also fails on invalid UTF-8.
        if (! preg_match('~^(?: |[^\p{Cc}\p{Cf}\p{Z}]){1,255}\z~u', $code)) {
            throw new \UnexpectedValueException('Tracking ID must be 1 to 255 printable characters, without invisible or unusual space characters.');
        }

        return [$day, $code, [
            $this->count($registrations, 'Sign Ups'),
            $this->count($firstDeposits, 'First Depositors'),
            $this->minorUnits($commission),
        ]];
    }

    private function count(string $value, string $column): int
    {
        // A value beyond the int range casts to PHP_INT_MAX, so the comparison still holds.
        if (! preg_match('~^\d+\z~', $value) || (int) $value > self::MAX_COUNT) {
            throw new \UnexpectedValueException("$column must be a whole number from 0 to ".self::MAX_COUNT.'.');
        }

        return (int) $value;
    }

    /** "-12.34" -> -1234, without floating point. */
    private function minorUnits(string $value): int
    {
        if (! preg_match('~^(-?)(\d+)\.(\d{2})\z~', $value, $m)) {
            throw new \UnexpectedValueException('Net Commission (ZAR) must look like 1234.56 or -0.75.');
        }

        $minor = (int) ($m[2].$m[3]);

        if ($minor > self::MAX_MINOR) {
            throw new \UnexpectedValueException('Net Commission (ZAR) is too large.');
        }

        return $m[1] === '-' ? -$minor : $minor;
    }

    /** @param  resource  $file */
    private function record($file): array|false
    {
        return fgetcsv($file, escape: '');
    }

    private function fail(?int $line, string $message): never
    {
        throw new InvalidReportFile([['line' => $line, 'message' => $message]]);
    }
}
