<?php

namespace Tests\Unit;

use App\PartnerReports\InvalidReportFile;
use App\PartnerReports\NorthbankCsv;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NorthbankCsvTest extends TestCase
{
    private const HEADER = 'Report Date,Tracking ID,Sign Ups,First Depositors,Net Commission (ZAR)';

    private array $files = [];

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        array_map('unlink', $this->files);
        parent::tearDown();
    }

    public function test_reads_the_fixture_grouped_by_day_and_code(): void
    {
        $this->assertSame([
            '2026-06-02' => [
                'NB-A' => [11, 2, 12045],
                'NB-B' => [5, 1, 5000],
                'NB-X' => [2, 0, -75],
            ],
        ], (new NorthbankCsv)->parse(__DIR__.'/../../fixtures/replacement.csv'));
    }

    public function test_days_and_codes_are_sorted_as_strings(): void
    {
        $days = $this->parse("03/06/2026,10,1,0,1.00\n02/06/2026,b,1,0,1.00\n02/06/2026,9,1,0,1.00\n02/06/2026,10,1,0,1.00");

        $this->assertSame(['2026-06-02', '2026-06-03'], array_keys($days));
        $this->assertSame(['10', '9', 'b'], array_map('strval', array_keys($days['2026-06-02'])));
    }

    public function test_accepts_bom_and_crlf(): void
    {
        $days = $this->parseRaw("\xEF\xBB\xBF".self::HEADER."\r\n02/06/2026,NB-A,1,0,1.00\r\n");

        $this->assertSame(['2026-06-02' => ['NB-A' => [1, 0, 100]]], $days);
    }

    public function test_accepts_a_bom_before_a_quoted_header_and_quoted_fields(): void
    {
        $header = '"'.str_replace(',', '","', self::HEADER).'"';

        $days = $this->parseRaw("\xEF\xBB\xBF$header\n\"02/06/2026\",\"NB-A\",\"1\",\"0\",\"1.00\"\n");

        $this->assertSame(['2026-06-02' => ['NB-A' => [1, 0, 100]]], $days);
    }

    public function test_blank_lines_are_ignored(): void
    {
        $days = $this->parse("02/06/2026,NB-A,1,0,1.00\n\n02/06/2026,NB-B,1,0,1.00\n\n\n");

        $this->assertCount(2, $days['2026-06-02']);
    }

    public function test_codes_are_trimmed_and_case_sensitive(): void
    {
        $days = $this->parse("02/06/2026,  NB-A  ,1,0,1.00\n02/06/2026,nb-a,2,0,1.00");

        $this->assertSame(['NB-A', 'nb-a'], array_keys($days['2026-06-02']));
    }

    public function test_signed_and_negative_zero_commission(): void
    {
        $days = $this->parse("02/06/2026,A,1,0,-0.00\n02/06/2026,B,1,0,-0.75\n02/06/2026,C,1,0,-1234.05\n02/06/2026,D,0,0,0.07");

        $this->assertSame([0, -75, -123405, 7], array_column($days['2026-06-02'], 2));
    }

    public function test_accepts_the_largest_values_that_fit(): void
    {
        $days = $this->parse('02/06/2026,A,2147483647,2147483647,-90071992547409.91');

        $this->assertSame([2147483647, 2147483647, -9007199254740991], $days['2026-06-02']['A']);
    }

    public function test_today_is_the_johannesburg_day(): void
    {
        // 22:30 UTC on 2 June is already 3 June in Johannesburg.
        CarbonImmutable::setTestNow('2026-06-02 22:30:00 UTC');
        $this->assertArrayHasKey('2026-06-03', $this->parse('03/06/2026,A,1,0,1.00'));

        CarbonImmutable::setTestNow('2026-06-02 21:59:00 UTC');
        $this->assertInvalid(self::HEADER."\n03/06/2026,A,1,0,1.00", 2, 'future');
    }

    public static function badRows(): array
    {
        return [
            'impossible date' => ['31/02/2026,A,1,0,1.00', 'date'],
            'US date order' => ['06/13/2026,A,1,0,1.00', 'date'],
            'ISO date' => ['2026-06-02,A,1,0,1.00', 'date'],
            'single digit day' => ['2/06/2026,A,1,0,1.00', 'date'],
            'year zero' => ['02/06/0000,A,1,0,1.00', 'date'],
            'future date' => ['01/01/2999,A,1,0,1.00', 'future'],
            'empty code' => ['02/06/2026,   ,1,0,1.00', 'Tracking ID'],
            'too long code' => ['02/06/2026,'.str_repeat('x', 256).',1,0,1.00', 'Tracking ID'],
            'code not UTF-8' => ["02/06/2026,NB-\xE9,1,0,1.00", 'Tracking ID'],
            'code with NUL' => ["02/06/2026,NB\0A,1,0,1.00", 'Tracking ID'],
            'zero-width space' => ["02/06/2026,NB-A\u{200B},1,0,1.00", 'Tracking ID'],
            'soft hyphen' => ["02/06/2026,NB-\u{AD}A,1,0,1.00", 'Tracking ID'],
            'BOM inside a code' => ["02/06/2026,\u{FEFF}NB-A,1,0,1.00", 'Tracking ID'],
            'non-breaking space' => ["02/06/2026,NB-A\u{A0},1,0,1.00", 'Tracking ID'],
            'ideographic space' => ["02/06/2026,NB\u{3000}A,1,0,1.00", 'Tracking ID'],
            'line separator' => ["02/06/2026,NB-A\u{2028},1,0,1.00", 'Tracking ID'],
            'negative count' => ['02/06/2026,A,-1,0,1.00', 'Sign Ups'],
            'fraction count' => ['02/06/2026,A,1,1.5,1.00', 'First Depositors'],
            'empty count' => ['02/06/2026,A,,0,1.00', 'Sign Ups'],
            'padded count' => ['02/06/2026,A, 1,0,1.00', 'Sign Ups'],
            'count overflows the column' => ['02/06/2026,A,2147483648,0,1.00', 'Sign Ups'],
            'huge count' => ['02/06/2026,A,1,99999999999999999999,1.00', 'First Depositors'],
            'thousands separator' => ['02/06/2026,A,1,0,"1,234.00"', 'Commission'],
            'space separator' => ['02/06/2026,A,1,0,1 234.00', 'Commission'],
            'one decimal' => ['02/06/2026,A,1,0,1.5', 'Commission'],
            'three decimals' => ['02/06/2026,A,1,0,1.500', 'Commission'],
            'no decimals' => ['02/06/2026,A,1,0,15', 'Commission'],
            'plus sign' => ['02/06/2026,A,1,0,+1.00', 'Commission'],
            'decimal comma' => ['02/06/2026,A,1,0,"1,00"', 'Commission'],
            'amount too large' => ['02/06/2026,A,1,0,90071992547409.92', 'Commission'],
            'amount overflows bigint' => ['02/06/2026,A,1,0,-99999999999999999999.00', 'Commission'],
            'extra column' => ['02/06/2026,A,1,0,1.00,x', 'columns'],
            'trailing comma' => ['02/06/2026,A,1,0,1.00,', 'columns'],
            'missing column' => ['02/06/2026,A,1,0', 'columns'],
        ];
    }

    #[DataProvider('badRows')]
    public function test_rejects_a_bad_row_with_its_line_number(string $row, string $reason): void
    {
        $this->assertInvalid(self::HEADER."\n02/06/2026,OK,1,0,1.00\n".$row, 3, $reason);
    }

    public static function badFiles(): array
    {
        return [
            'empty file' => ['', 1, 'header'],
            'header only' => [self::HEADER."\n", null, 'no data rows'],
            'reordered header' => ['Tracking ID,Report Date,Sign Ups,First Depositors,Net Commission (ZAR)', 1, 'header'],
            'extra header column' => [self::HEADER.',Currency', 1, 'header'],
            'missing header column' => ['Report Date,Tracking ID,Sign Ups,First Depositors', 1, 'header'],
            'no header' => ['02/06/2026,A,1,0,1.00', 1, 'header'],
            'repeated code on a day' => [self::HEADER."\n02/06/2026,A,1,0,1.00\n02/06/2026, A ,2,0,1.00", 3, 'line 2'],
            'day total too large' => [self::HEADER."\n02/06/2026,A,1,0,90071992547409.91\n02/06/2026,B,1,0,-0.01", 3, 'total'],
        ];
    }

    #[DataProvider('badFiles')]
    public function test_rejects_a_bad_file(string $contents, ?int $line, string $reason): void
    {
        $this->assertInvalid($contents, $line, $reason);
    }

    public function test_line_numbers_follow_multi_line_quoted_fields(): void
    {
        $this->assertInvalid(self::HEADER."\n02/06/2026,\"A\nB\",1,0,1.00\n02/06/2026,C,x,0,1.00", 2, 'Tracking ID');
        $errors = $this->errors(self::HEADER."\n02/06/2026,\"A\nB\",1,0,1.00\n02/06/2026,C,x,0,1.00");
        $this->assertSame(4, $errors[1]['line']);
    }

    public function test_reports_several_errors_but_not_an_unbounded_number(): void
    {
        $errors = $this->errors(self::HEADER.str_repeat("\nbad,A,1,0,1.00", 500));

        $this->assertCount(100, $errors);
        $this->assertSame(2, $errors[0]['line']);
    }

    public function test_ordinary_spaces_and_non_latin_letters_are_kept(): void
    {
        $days = $this->parse("02/06/2026,spring promo é,1,0,1.00");

        $this->assertSame(['spring promo é'], array_keys($days['2026-06-02']));
    }

    public function test_file_size_limit(): void
    {
        $head = self::HEADER."\n02/06/2026,A,1,0,1.00\n";
        $atLimit = $head.str_repeat("\n", 5 * 1024 * 1024 - strlen($head));

        $this->assertCount(1, $this->parseRaw($atLimit));
        $this->assertInvalid($atLimit."\n", null, '5 MB');
    }

    public function test_unreadable_file(): void
    {
        foreach (['/nonexistent.csv', __DIR__] as $path) {
            try {
                (new NorthbankCsv)->parse($path);
                $this->fail('Expected InvalidReportFile');
            } catch (InvalidReportFile $e) {
                $this->assertStringContainsString('read', $e->getMessage());
            }
        }
    }

    private function parse(string $rows): array
    {
        return $this->parseRaw(self::HEADER."\n".$rows);
    }

    private function parseRaw(string $contents): array
    {
        $path = tempnam(sys_get_temp_dir(), 'nb');
        $this->files[] = $path;
        file_put_contents($path, $contents);

        return (new NorthbankCsv)->parse($path);
    }

    private function errors(string $contents): array
    {
        try {
            $this->parseRaw($contents);
        } catch (InvalidReportFile $e) {
            return $e->errors;
        }
        $this->fail('The file was accepted.');
    }

    private function assertInvalid(string $contents, ?int $line, string $reason): void
    {
        $error = $this->errors($contents)[0];

        $this->assertSame($line, $error['line']);
        $this->assertStringContainsStringIgnoringCase($reason, $error['message']);
    }
}
