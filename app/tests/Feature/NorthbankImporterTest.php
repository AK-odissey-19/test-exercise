<?php

namespace Tests\Feature;

use App\PartnerReports\InvalidReportFile;
use App\PartnerReports\NorthbankImporter;
use App\PartnerReports\StaleReportFile;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\NorthbankFiles;
use Tests\TestCase;

class NorthbankImporterTest extends TestCase
{
    use NorthbankFiles;
    use RefreshDatabase;

    public function test_both_deliveries_match_the_portal(): void
    {
        $this->import($this->fixture('initial'));
        $this->assertSame([18, 4, 19345], $this->totals('2026-06-02')); // not yet what the portal shows

        $this->import($this->fixture('replacement'));

        foreach (array_slice(file($this->fixture('portal'), FILE_IGNORE_NEW_LINES), 1) as $line) {
            [$day, $registrations, $firstDeposits, $commission] = explode(',', $line);
            $this->assertSame(
                [(int) $registrations, (int) $firstDeposits, (int) str_replace('.', '', $commission)],
                $this->totals($day),
                $day,
            );
        }
    }

    public function test_dashboard_shows_mapped_campaigns_and_unassigned_codes_first(): void
    {
        $this->import($this->fixture('replacement'));

        $this->assertSame([
            ['campaign' => null, 'registrations' => 2, 'first_deposits' => 0, 'commission_minor' => -75],
            ['campaign' => 101, 'registrations' => 11, 'first_deposits' => 2, 'commission_minor' => 12045],
            ['campaign' => 202, 'registrations' => 5, 'first_deposits' => 1, 'commission_minor' => 5000],
        ], $this->summary('2026-06-02'));
    }

    public function test_lowercase_codes_are_unassigned(): void
    {
        $this->import($this->csv('02/06/2026,nb-a,1,0,1.00', '02/06/2026, NB-B ,2,0,1.00'));

        $this->assertSame([null, 202], array_column($this->summary('2026-06-02'), 'campaign'));
    }

    public function test_correction_leaves_absent_days_and_other_partners_untouched(): void
    {
        DB::table('partner_reports')->insert([
            'partner' => 'legacy', 'day' => '2026-06-02', 'code' => 'NB-OLD', 'campaign' => 7,
            'registrations' => 4, 'first_deposits' => 1, 'commission_minor' => 1250,
        ]);
        $this->import($this->fixture('initial'));
        $this->import($this->fixture('replacement')); // has no rows for 3 June

        $this->assertSame([4, 0, 0], $this->totals('2026-06-03'));
        $this->assertSame(
            [['campaign' => 7, 'registrations' => 4, 'first_deposits' => 1, 'commission_minor' => 1250]],
            $this->summary('2026-06-02', 'legacy'),
        );
    }

    public function test_an_applied_import_is_recorded_with_the_content_of_each_day(): void
    {
        $first = $this->import($this->fixture('initial'));
        $this->import($this->fixture('replacement'));

        $this->assertDatabaseHas('partner_report_imports', [
            'id' => $first->importId, 'partner' => 'northbank_za', 'file_name' => 'report.csv',
            'file_sha256' => $first->sha256, 'row_count' => 4, 'forced' => false,
        ]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first->sha256);
        // 2 June has had two contents, 3 June one.
        $this->assertSame(
            ['2026-06-02', '2026-06-02', '2026-06-03'],
            DB::table('partner_report_day_hashes')->orderBy('day')->pluck('day')->all(),
        );
    }

    public static function redeliveries(): array
    {
        return [
            'daily file repeats a weekly day, correction, daily again' => [['weekly', 'daily', 'correction'], 'daily'],
            'weekly, daily, correction, weekly again' => [['weekly', 'daily', 'correction'], 'weekly'],
            'daily file first seen after the correction' => [['weekly', 'correction'], 'daily'],
        ];
    }

    #[DataProvider('redeliveries')]
    public function test_old_numbers_of_a_day_do_not_return_without_force(array $applied, string $again): void
    {
        $files = [
            'weekly' => $this->csv('02/06/2026,NB-A,10,2,100.00', '03/06/2026,NB-A,4,0,0.00'),
            'daily' => $this->csv('02/06/2026,NB-A,10,2,100.00'),
            'correction' => $this->csv('02/06/2026,NB-A,11,3,150.00'),
        ];
        foreach ($applied as $name) {
            $this->import($files[$name]);
        }
        $before = $this->snapshot();

        $this->assertTrue(app(NorthbankImporter::class)->preview($files[$again])->stale);
        try {
            $this->import($files[$again]);
            $this->fail('Expected StaleReportFile');
        } catch (StaleReportFile) {
        }
        $this->assertSame($before, $this->snapshot());

        $this->import($files[$again], force: true);
        $this->assertSame([10, 2, 10000], $this->totals('2026-06-02'));
    }

    public function test_an_unchanged_run_records_the_days_it_saw(): void
    {
        DB::table('partner_reports')->insert([
            'partner' => 'northbank_za', 'day' => '2026-06-02', 'code' => 'NB-A', 'campaign' => 101,
            'registrations' => 10, 'first_deposits' => 2, 'commission_minor' => 10000,
        ]);
        $old = $this->csv('02/06/2026,NB-A,10,2,100.00');

        app(NorthbankImporter::class)->preview($old);
        $this->assertDatabaseCount('partner_report_day_hashes', 0);

        $this->assertTrue($this->import($old)->unchanged);
        $this->assertDatabaseCount('partner_report_day_hashes', 1);
        $this->assertDatabaseCount('partner_report_imports', 0);

        $this->import($this->csv('02/06/2026,NB-A,11,3,150.00'));
        $this->assertTrue(app(NorthbankImporter::class)->preview($old)->stale);
    }

    public function test_a_new_day_next_to_an_unchanged_one_needs_no_force(): void
    {
        $this->import($this->csv('02/06/2026,NB-A,10,2,100.00'));

        $result = $this->import($this->csv('02/06/2026,NB-A,10,2,100.00', '03/06/2026,NB-A,1,0,1.00'));

        $this->assertFalse($result->stale);
        $this->assertNotNull($result->importId);
    }

    public function test_replaying_the_applied_file_changes_nothing(): void
    {
        $this->import($this->fixture('initial'));
        $before = $this->snapshot();

        $result = $this->import($this->fixture('initial'));

        $this->assertTrue($result->unchanged);
        $this->assertFalse($result->stale);
        $this->assertNull($result->importId);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_same_rows_in_another_order_are_the_same_file(): void
    {
        $a = $this->import($this->csv('02/06/2026,A,1,0,1.00', '02/06/2026,B,1,0,1.00'));
        $b = $this->import($this->csv('02/06/2026,B,1,0,1.00', '02/06/2026,A,1,0,1.00'));

        $this->assertSame($a->sha256, $b->sha256);
        $this->assertTrue($b->unchanged);
    }

    public function test_a_superseded_file_is_refused_and_nothing_is_recorded(): void
    {
        $this->import($this->fixture('initial'));
        $this->import($this->fixture('replacement'));
        $before = $this->snapshot();

        try {
            $this->import($this->fixture('initial'));
            $this->fail('Expected StaleReportFile');
        } catch (StaleReportFile $e) {
            $this->assertTrue($e->result->stale);
        }

        $this->assertSame($before, $this->snapshot());
    }

    public function test_force_applies_a_superseded_file(): void
    {
        $this->import($this->fixture('initial'));
        $this->import($this->fixture('replacement'));

        $result = $this->import($this->fixture('initial'), force: true);

        $this->assertSame([18, 4, 19345], $this->totals('2026-06-02'));
        $this->assertDatabaseHas('partner_report_imports', ['id' => $result->importId, 'forced' => true]);
    }

    public function test_force_on_an_unchanged_file_writes_nothing(): void
    {
        $this->import($this->fixture('initial'));
        $before = $this->snapshot();

        $this->assertTrue($this->import($this->fixture('initial'), force: true)->unchanged);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_campaign_that_differs_is_a_change(): void
    {
        DB::table('partner_reports')->insert([
            'partner' => 'northbank_za', 'day' => '2026-06-02', 'code' => 'NB-A', 'campaign' => null,
            'registrations' => 1, 'first_deposits' => 0, 'commission_minor' => 100,
        ]);

        $this->assertFalse($this->import($this->csv('02/06/2026,NB-A,1,0,1.00'))->unchanged);
        $this->assertSame([101], array_column($this->summary('2026-06-02'), 'campaign'));
    }

    public function test_preview_reports_the_consequences_and_writes_nothing(): void
    {
        $this->import($this->csv('02/06/2026,NB-A,10,2,123.45', '02/06/2026,123,3,1,20.00'));
        $before = $this->snapshot();

        $result = app(NorthbankImporter::class)->preview($this->csv(
            '02/06/2026,NB-A,11,2,120.45', '02/06/2026,456,2,0,-0.75', '04/06/2026,NB-B,1,0,1.00',
        ));

        $this->assertSame($before, $this->snapshot());
        $this->assertNull($result->importId);
        $this->assertFalse($result->unchanged);
        $this->assertFalse($result->stale);
        $this->assertSame([
            [
                'day' => '2026-06-02',
                'before' => ['registrations' => 13, 'first_deposits' => 3, 'commission_minor' => 14345],
                'after' => ['registrations' => 13, 'first_deposits' => 2, 'commission_minor' => 11970],
                'removed_codes' => ['123'],
                'unassigned_codes' => ['456'],
            ],
            [
                'day' => '2026-06-04',
                'before' => null,
                'after' => ['registrations' => 1, 'first_deposits' => 0, 'commission_minor' => 100],
                'removed_codes' => [],
                'unassigned_codes' => [],
            ],
        ], $result->days);
    }

    public function test_preview_marks_a_superseded_file(): void
    {
        $this->import($this->fixture('initial'));
        $this->import($this->fixture('replacement'));

        $this->assertTrue(app(NorthbankImporter::class)->preview($this->fixture('initial'))->stale);
    }

    public function test_a_malformed_file_changes_nothing(): void
    {
        $this->import($this->fixture('initial'));
        $before = $this->snapshot();

        try {
            $this->import($this->csv('02/06/2026,NB-A,1,0,1.00', '31/06/2026,NB-A,1,0,1.00'));
            $this->fail('Expected InvalidReportFile');
        } catch (InvalidReportFile) {
        }

        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_failure_in_the_middle_of_writing_changes_nothing(): void
    {
        $this->import($this->fixture('initial'));
        $before = $this->snapshot();
        $this->requirePostgres();
        // Fails inside PostgreSQL after the old rows are deleted and a first batch is inserted.
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION fail_on_boom() RETURNS trigger LANGUAGE plpgsql AS
            $$ BEGIN IF NEW.code = 'ZZ-BOOM' THEN RAISE EXCEPTION 'boom'; END IF; RETURN NEW; END $$;
            CREATE TRIGGER fail_on_boom BEFORE INSERT ON partner_reports
            FOR EACH ROW EXECUTE FUNCTION fail_on_boom();
            SQL);
        $rows = array_map(fn (int $i) => "02/06/2026,C$i,1,0,1.00", range(1, 1500));

        try {
            $this->import($this->csv(...$rows, ...['02/06/2026,ZZ-BOOM,1,0,1.00']));
            $this->fail('Expected QueryException');
        } catch (QueryException $e) {
            $this->assertStringContainsString('boom', $e->getMessage());
        }

        $this->assertSame($before, $this->snapshot());
    }

    public function test_imports_for_the_partner_wait_for_each_other(): void
    {
        $this->requirePostgres();
        $db = config('database.connections.pgsql');
        $other = new PDO("pgsql:host={$db['host']};port={$db['port']};dbname={$db['database']}", $db['username'], $db['password']);
        $other->beginTransaction();
        $other->query("SELECT pg_advisory_xact_lock(hashtext('partner-reports:northbank_za'))");
        DB::statement("SET LOCAL lock_timeout = '200ms'");

        try {
            $this->import($this->fixture('initial'));
            $this->fail('The import did not wait for the lock.');
        } catch (QueryException $e) {
            $this->assertSame('55P03', $e->getCode()); // lock_not_available
        } finally {
            $other->rollBack();
        }

        $this->assertDatabaseCount('partner_reports', 0);
    }

    /** The largest upload the HTTP limit allows (5 MB, about 175,000 rows), on PHP's default memory limit. */
    public function test_the_largest_accepted_upload_fits_in_memory(): void
    {
        $rows = [];
        for ($day = 1; $day <= 28; $day++) {
            for ($code = 0; $code < 6250; $code++) {
                $rows[] = sprintf('%02d/02/2026,C%d,1,0,1.00', $day, $code);
            }
        }
        $file = $this->csv(...$rows);
        unset($rows);
        $this->assertLessThan(5120 * 1024, filesize($file));
        $limit = ini_set('memory_limit', '128M');

        try {
            $this->import($file);
            app(NorthbankImporter::class)->preview($file);
        } finally {
            ini_set('memory_limit', $limit);
        }

        $this->assertDatabaseCount('partner_reports', 175000);
    }

    private function requirePostgres(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Uses PostgreSQL features.');
        }
    }

    private function import(string $path, bool $force = false): \App\PartnerReports\ImportResult
    {
        return app(NorthbankImporter::class)->import($path, 'report.csv', $force);
    }
}
