<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\NorthbankFiles;
use Tests\TestCase;

class ImportNorthbankCommandTest extends TestCase
{
    use NorthbankFiles;
    use RefreshDatabase;

    public function test_correction_is_printed_and_shown_on_the_dashboard(): void
    {
        [$code, $output] = $this->import($this->fixture('initial'));
        $this->assertSame(0, $code);
        $this->assertStringContainsString("2026-06-02: none -> 18 / 4 / 193.45\n", $output);
        $this->assertStringContainsString('unassigned codes: NB-OLD', $output);
        $this->assertStringContainsString('Imported 4 rows as import #', $output);

        [$code, $output] = $this->import($this->fixture('replacement'));
        $this->assertSame(0, $code);
        $this->assertStringContainsString("2026-06-02: 18 / 4 / 193.45 -> 18 / 3 / 169.70\n", $output);
        $this->assertStringContainsString('removed codes: NB-OLD', $output);
        $this->assertStringContainsString('unassigned codes: NB-X', $output);
        $this->assertSame([18, 3, 16970], $this->totals('2026-06-02'));
        $this->assertSame([4, 0, 0], $this->totals('2026-06-03'));
    }

    public function test_negative_amounts_under_one_rand_are_printed_with_their_sign(): void
    {
        [, $output] = $this->import($this->csv('02/06/2026,A,1,0,-0.75'));

        $this->assertStringContainsString("-> 1 / 0 / -0.75\n", $output);
    }

    public function test_replay_succeeds_and_changes_nothing(): void
    {
        $this->import($this->fixture('initial'));
        $before = $this->snapshot();

        [$code, $output] = $this->import($this->fixture('initial'));

        $this->assertSame(0, $code);
        $this->assertStringContainsString('No changes', $output);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_superseded_file_exits_2_until_forced(): void
    {
        $this->import($this->fixture('initial'));
        $this->import($this->fixture('replacement'));
        $before = $this->snapshot();

        [$code, $output] = $this->import($this->fixture('initial'));
        $this->assertSame(2, $code);
        $this->assertStringContainsString('--force', $output);
        $this->assertStringContainsString('18 / 3 / 169.70 -> 18 / 4 / 193.45', $output);
        $this->assertSame($before, $this->snapshot());

        [$code] = $this->import($this->fixture('initial'), ['--force' => true]);
        $this->assertSame(0, $code);
        $this->assertSame([18, 4, 19345], $this->totals('2026-06-02'));
    }

    public function test_dry_run_writes_nothing_and_exits_0_even_for_a_superseded_file(): void
    {
        [$code, $output] = $this->import($this->fixture('initial'), ['--dry-run' => true]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Dry run', $output);
        $this->assertDatabaseCount('partner_reports', 0);
        $this->assertDatabaseCount('partner_report_imports', 0);

        $this->import($this->fixture('initial'));
        $this->import($this->fixture('replacement'));
        $before = $this->snapshot();

        [$code, $output] = $this->import($this->fixture('initial'), ['--dry-run' => true]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('--force', $output);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_malformed_file_exits_1_names_the_lines_and_keeps_the_report(): void
    {
        $this->import($this->fixture('initial'));
        $before = $this->snapshot();

        [$code, $output] = $this->import($this->csv('02/06/2026,NB-A,1,0,1.00', '02/06/2026,NB-B,x,0,1.00'));

        $this->assertSame(1, $code);
        $this->assertStringContainsString('line 3: Sign Ups', $output);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame([18, 4, 19345], $this->totals('2026-06-02'));
    }

    public function test_a_file_over_the_size_limit_exits_1_with_a_message(): void
    {
        $file = $this->csv(...array_fill(0, 220000, '02/06/2026,NB-A,1,0,1.00'));

        [$code, $output] = $this->import($file);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('larger than 5 MB', $output);
        $this->assertDatabaseCount('partner_reports', 0);
    }

    public function test_a_missing_file_exits_1(): void
    {
        [$code, $output] = $this->import('/nonexistent.csv');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Cannot read the file', $output);
    }

    /** @return array{int, string} */
    private function import(string $file, array $options = []): array
    {
        $code = Artisan::call('partner-reports:import-northbank', ['file' => $file] + $options);

        return [$code, Artisan::output()];
    }
}
