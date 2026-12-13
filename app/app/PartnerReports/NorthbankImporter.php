<?php

namespace App\PartnerReports;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A file is a complete snapshot of Northbank for every day in it: applying it replaces those days.
 * The command and the HTTP endpoints both go through here, so a preview cannot disagree with an import.
 */
class NorthbankImporter
{
    public const PARTNER = 'northbank_za';

    private const CAMPAIGNS = ['NB-A' => 101, 'NB-B' => 202];

    // PHP's default 128M is not enough for the largest accepted upload (5 MB, about 175,000 rows).
    private const MEMORY_LIMIT = '512M';

    public function __construct(private readonly NorthbankCsv $csv) {}

    /** @throws InvalidReportFile */
    public function preview(string $path): ImportResult
    {
        $days = $this->read($path);

        $stored = $this->stored($days);

        return $this->compare($days, $stored, $this->stateToken($stored));
    }

    /**
     * @param  ?string  $expectedState  the state token of the preview the caller decided on
     *
     * @throws InvalidReportFile
     * @throws StaleReportFile
     * @throws ReportStateChanged
     */
    public function import(string $path, string $fileName, bool $force = false, ?string $expectedState = null): ImportResult
    {
        $days = $this->read($path);

        return DB::transaction(function () use ($days, $fileName, $force, $expectedState) {
            // One writer per partner; released at commit or rollback. SQLite has one writer anyway.
            if (DB::getDriverName() === 'pgsql') {
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['partner-reports:'.self::PARTNER]);
            }

            $stored = $this->stored($days);

            if ($expectedState !== null && $expectedState !== $this->stateToken($stored)) {
                throw new ReportStateChanged;
            }

            $result = $this->compare($days, $stored);

            if ($result->stale && ! $force) {
                throw new StaleReportFile($result);
            }

            // Also for an unchanged run: a later correction must be able to tell that these rows are old.
            $this->remember($days);

            return $result->unchanged ? $result : $this->replace($days, $result, $fileName, $force);
        });
    }

    private function read(string $path): array
    {
        $limit = ini_parse_quantity(ini_get('memory_limit'));

        if ($limit > 0 && $limit < ini_parse_quantity(self::MEMORY_LIMIT)) {
            ini_set('memory_limit', self::MEMORY_LIMIT);
        }

        return $this->csv->parse($path);
    }

    /** The partner's stored rows for the days of the file, grouped by day. */
    private function stored(array $days): Collection
    {
        return DB::table('partner_reports')
            ->where('partner', self::PARTNER)
            ->whereIn('day', array_keys($days))
            ->get()
            ->groupBy('day');
    }

    private function compare(array $days, Collection $stored, ?string $stateToken = null): ImportResult
    {
        $changed = [];
        $report = [];

        foreach ($days as $day => $codes) {
            $old = [];

            foreach ($stored->get($day, []) as $row) {
                $old[$row->code] = [(int) $row->registrations, (int) $row->first_deposits, (int) $row->commission_minor, $row->campaign];
            }

            $new = [];
            $unassigned = [];

            foreach ($codes as $code => $values) {
                $campaign = self::CAMPAIGNS[$code] ?? null;
                $new[$code] = [...$values, $campaign];

                if ($campaign === null) {
                    $unassigned[] = (string) $code;
                }
            }

            ksort($old, SORT_STRING);

            if ($old !== $new) {
                $changed[] = $this->dayHash($day, $codes);
            }
            $removed = array_map('strval', array_keys(array_diff_key($old, $new)));

            $report[] = [
                'day' => $day,
                'before' => $old === [] ? null : $this->totals($old),
                'after' => $this->totals($new),
                'removed_codes' => $removed,
                'unassigned_codes' => $unassigned,
            ];
        }

        // Superseded: a day would go back to rows it has been delivered with before.
        $stale = $changed !== [] && DB::table('partner_report_day_hashes')
            ->where('partner', self::PARTNER)
            ->whereIn('day_sha256', $changed)
            ->exists();

        return new ImportResult($this->fileHash($days), $stale, $changed === [], null, array_sum(array_map('count', $days)), $report, $stateToken);
    }

    private function replace(array $days, ImportResult $result, string $fileName, bool $force): ImportResult
    {
        $importId = DB::table('partner_report_imports')->insertGetId([
            'partner' => self::PARTNER,
            // The name comes from the uploader: make it safe for the column.
            'file_name' => mb_substr(str_replace("\0", '', mb_scrub($fileName)), 0, 255),
            'file_sha256' => $result->sha256,
            'row_count' => $result->rowCount,
            'forced' => $force,
            'imported_at' => now(),
        ]);

        DB::table('partner_reports')
            ->where('partner', self::PARTNER)
            ->whereIn('day', array_keys($days))
            ->delete();

        $rows = [];

        foreach ($days as $day => $codes) {
            foreach ($codes as $code => [$registrations, $firstDeposits, $commission]) {
                $rows[] = [
                    'partner' => self::PARTNER,
                    'day' => $day,
                    'code' => (string) $code,
                    'campaign' => self::CAMPAIGNS[$code] ?? null,
                    'registrations' => $registrations,
                    'first_deposits' => $firstDeposits,
                    'commission_minor' => $commission,
                ];
            }
        }

        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table('partner_reports')->insert($chunk);
        }

        return new ImportResult($result->sha256, $result->stale, false, $importId, $result->rowCount, $result->days);
    }

    /** Changes whenever a stored value of these days does; row ids do not count. */
    private function stateToken(Collection $stored): string
    {
        $rows = $stored->flatten(1)
            ->map(fn (object $row) => json_encode([
                $row->partner, $row->day, $row->code, $row->campaign,
                $row->registrations, $row->first_deposits, $row->commission_minor,
            ], JSON_THROW_ON_ERROR))
            ->sort(SORT_STRING);

        return hash('sha256', $rows->implode("\n"));
    }

    private function remember(array $days): void
    {
        $hashes = [];

        foreach ($days as $day => $codes) {
            $hashes[] = ['partner' => self::PARTNER, 'day' => $day, 'day_sha256' => $this->dayHash($day, $codes)];
        }

        foreach (array_chunk($hashes, 1000) as $chunk) {
            DB::table('partner_report_day_hashes')->insertOrIgnore($chunk);
        }
    }

    private function totals(array $rows): array
    {
        return [
            'registrations' => array_sum(array_column($rows, 0)),
            'first_deposits' => array_sum(array_column($rows, 1)),
            'commission_minor' => array_sum(array_column($rows, 2)),
        ];
    }

    /** Content identity of a file, whatever the order of its lines. */
    private function fileHash(array $days): string
    {
        $hash = hash_init('sha256');

        foreach ($days as $day => $codes) {
            hash_update($hash, $this->dayHash($day, $codes));
        }

        return hash_final($hash);
    }

    /** Content identity of one day: its parsed rows, already sorted by code. */
    private function dayHash(string $day, array $codes): string
    {
        $hash = hash_init('sha256');

        foreach ($codes as $code => $values) {
            hash_update($hash, json_encode([$day, (string) $code, ...$values], JSON_THROW_ON_ERROR)."\n");
        }

        return hash_final($hash);
    }
}
