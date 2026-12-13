<?php

namespace App\Console\Commands;

use App\PartnerReports\ImportResult;
use App\PartnerReports\InvalidReportFile;
use App\PartnerReports\NorthbankImporter;
use App\PartnerReports\StaleReportFile;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

class ImportNorthbankReport extends Command
{
    /** Exit code of a superseded file refused without --force; invalid files exit 1. */
    private const STALE = 2;

    protected $signature = 'partner-reports:import-northbank
        {file : Northbank Affiliate Report (CSV)}
        {--dry-run : Show what would change and write nothing}
        {--force : Apply a file that brings back rows of a day that have since been replaced}';

    protected $description = 'Import one Northbank ZA report; it replaces the days present in the file';

    public function handle(NorthbankImporter $importer): int
    {
        $file = $this->argument('file');

        try {
            $result = $this->option('dry-run')
                ? $importer->preview($file)
                : $importer->import($file, basename($file), (bool) $this->option('force'));
        } catch (InvalidReportFile $e) {
            $this->error($e->getMessage());

            foreach ($e->errors as ['line' => $line, 'message' => $message]) {
                if ($line !== null) {
                    $this->line(OutputFormatter::escape("line $line: $message"));
                }
            }

            return self::FAILURE;
        } catch (StaleReportFile $e) {
            $this->report($e->result);
            $this->error($e->getMessage().' Use --force to apply them again.');

            return self::STALE;
        }

        $this->report($result);

        if ($result->unchanged) {
            $this->info('No changes: the stored report already matches this file.');
        } elseif ($this->option('dry-run')) {
            if ($result->stale) {
                $this->warn('Superseded file: it would bring back rows that have since been replaced. The import needs --force.');
            }
            $this->info('Dry run: nothing was written.');
        } else {
            $this->info("Imported {$result->rowCount} rows as import #{$result->importId}.");
        }

        return self::SUCCESS;
    }

    private function report(ImportResult $result): void
    {
        $this->line('Per day, stored -> file: registrations / first deposits / commission (ZAR)');

        foreach ($result->days as $day) {
            $this->line("{$day['day']}: {$this->totals($day['before'])} -> {$this->totals($day['after'])}");

            foreach (['removed codes' => $day['removed_codes'], 'unassigned codes' => $day['unassigned_codes']] as $label => $codes) {
                if ($codes !== []) {
                    $this->line(OutputFormatter::escape("  $label: ".implode(', ', $codes)));
                }
            }
        }
    }

    private function totals(?array $totals): string
    {
        if ($totals === null) {
            return 'none';
        }

        $minor = $totals['commission_minor'];
        $amount = sprintf('%s%d.%02d', $minor < 0 ? '-' : '', intdiv(abs($minor), 100), abs($minor) % 100);

        return "{$totals['registrations']} / {$totals['first_deposits']} / $amount";
    }
}
