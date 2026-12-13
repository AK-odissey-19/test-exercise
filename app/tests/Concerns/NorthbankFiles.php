<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

trait NorthbankFiles
{
    private array $reportFiles = [];

    protected function tearDown(): void
    {
        array_map('unlink', $this->reportFiles);
        parent::tearDown();
    }

    private function fixture(string $name): string
    {
        return base_path("fixtures/$name.csv");
    }

    /** A Northbank file with the given data rows. */
    private function csv(string ...$rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'nb');
        $this->reportFiles[] = $path;
        file_put_contents($path, implode("\n", [
            'Report Date,Tracking ID,Sign Ups,First Depositors,Net Commission (ZAR)', ...$rows,
        ])."\n");

        return $path;
    }

    /** Everything the importer may write, to prove that nothing changed. */
    private function snapshot(): array
    {
        return array_map(fn (string $table) => DB::table($table)->get()->map(fn ($row) => (array) $row)->sortBy(
            fn (array $row) => json_encode($row)
        )->values()->all(), ['partner_reports', 'partner_report_imports', 'partner_report_day_hashes']);
    }

    private function summary(string $day, string $partner = 'northbank_za'): array
    {
        return $this->getJson("/reports/partners-summary?partner=$partner&day=$day")->assertOk()->json('data');
    }

    private function totals(string $day): array
    {
        $rows = $this->summary($day);

        return [
            array_sum(array_column($rows, 'registrations')),
            array_sum(array_column($rows, 'first_deposits')),
            array_sum(array_column($rows, 'commission_minor')),
        ];
    }
}
