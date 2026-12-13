<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\NorthbankFiles;
use Tests\TestCase;

class NorthbankHttpTest extends TestCase
{
    use NorthbankFiles;
    use RefreshDatabase;

    private const PREVIEW = '/api/partners/northbank/preview';

    private const IMPORTS = '/api/partners/northbank/imports';

    public function test_preview_has_the_contract_shape_and_writes_nothing(): void
    {
        $this->send(self::IMPORTS, $this->fixture('initial'))->assertCreated();
        $before = $this->snapshot();

        $response = $this->send(self::PREVIEW, $this->fixture('replacement'))->assertOk();

        $this->assertSame($before, $this->snapshot());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $response->json('data.file_sha256'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $response->json('data.state_token'));
        $response->assertExactJson(['data' => [
            'file_sha256' => $response->json('data.file_sha256'),
            'state_token' => $response->json('data.state_token'),
            'stale' => false,
            'unchanged' => false,
            'import_id' => null,
            'days' => [[
                'day' => '2026-06-02',
                'before' => ['registrations' => 18, 'first_deposits' => 4, 'commission_minor' => 19345],
                'after' => ['registrations' => 18, 'first_deposits' => 3, 'commission_minor' => 16970],
                'removed_codes' => ['NB-OLD'],
                'unassigned_codes' => ['NB-X'],
            ]],
        ]]);
    }

    public function test_import_returns_201_with_the_import_id_and_reaches_the_dashboard(): void
    {
        $response = $this->send(self::IMPORTS, $this->fixture('initial'))->assertCreated();

        $id = DB::table('partner_report_imports')->value('id');
        $response->assertJsonPath('data.import_id', $id)
            ->assertJsonPath('data.unchanged', false)
            ->assertJsonPath('data.days.0.before', null)
            ->assertJsonMissingPath('data.state_token');
        $this->assertSame('initial.csv', DB::table('partner_report_imports')->value('file_name'));
        $this->assertSame([18, 4, 19345], $this->totals('2026-06-02'));
    }

    public function test_an_unchanged_file_is_200_on_both_endpoints(): void
    {
        $this->send(self::IMPORTS, $this->fixture('initial'));
        $before = $this->snapshot();

        foreach ([self::PREVIEW, self::IMPORTS] as $url) {
            $this->send($url, $this->fixture('initial'))->assertOk()
                ->assertJsonPath('data.unchanged', true)
                ->assertJsonPath('data.stale', false)
                ->assertJsonPath('data.import_id', null);
        }

        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_superseded_file_is_409_until_forced(): void
    {
        $this->send(self::IMPORTS, $this->fixture('initial'));
        $this->send(self::IMPORTS, $this->fixture('replacement'));
        $before = $this->snapshot();

        $this->send(self::PREVIEW, $this->fixture('initial'))->assertOk()->assertJsonPath('data.stale', true);

        foreach ([[], ['force' => '0'], ['force' => 'false']] as $fields) {
            $response = $this->send(self::IMPORTS, $this->fixture('initial'), $fields)->assertConflict();
            $this->assertSame(['message', 'code'], array_keys($response->json()));
            $this->assertSame('superseded', $response->json('code'));
        }
        $this->assertSame($before, $this->snapshot());

        $this->send(self::IMPORTS, $this->fixture('initial'), ['force' => 'true'])->assertCreated()
            ->assertJsonPath('data.stale', true);
        $this->assertSame([18, 4, 19345], $this->totals('2026-06-02'));
    }

    public function test_import_applies_when_the_state_is_still_the_previewed_one(): void
    {
        $this->send(self::IMPORTS, $this->fixture('initial'));
        $token = $this->token($this->fixture('replacement'));

        $this->send(self::IMPORTS, $this->fixture('replacement'), ['expected_state' => $token])->assertCreated();
    }

    public function test_import_is_refused_when_the_report_changed_since_the_preview(): void
    {
        $this->send(self::IMPORTS, $this->fixture('initial'));
        $token = $this->token($this->fixture('replacement'));
        // Only a campaign differs: it is still a different report.
        DB::table('partner_reports')->where(['code' => 'NB-A', 'day' => '2026-06-02'])->update(['campaign' => null]);
        $before = $this->snapshot();

        foreach ([[], ['force' => '1']] as $fields) {
            $this->send(self::IMPORTS, $this->fixture('replacement'), ['expected_state' => $token] + $fields)
                ->assertConflict()
                ->assertExactJson([
                    'message' => 'The report changed since the preview. Preview again.',
                    'code' => 'state_changed',
                ]);
        }

        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_state_token_covers_only_the_days_of_the_file(): void
    {
        $file = $this->csv('02/06/2026,NB-A,1,0,1.00');
        $empty = $this->token($file);

        $this->send(self::IMPORTS, $this->csv('03/06/2026,NB-A,1,0,1.00'));
        $this->assertSame($empty, $this->token($file));

        $this->send(self::IMPORTS, $this->csv('02/06/2026,NB-B,1,0,1.00'));
        $this->assertNotSame($empty, $this->token($file));
    }

    public function test_an_invalid_file_is_422_with_line_errors(): void
    {
        $file = $this->csv('02/06/2026,NB-A,x,0,1.00');

        foreach ([self::PREVIEW, self::IMPORTS] as $url) {
            $response = $this->send($url, $file)->assertUnprocessable();
            $this->assertSame(['message', 'errors'], array_keys($response->json()));
            $this->assertSame(2, $response->json('errors.0.line'));
            $this->assertStringContainsString('Sign Ups', $response->json('errors.0.message'));
        }

        $this->assertDatabaseCount('partner_report_imports', 0);
    }

    public function test_request_problems_use_the_same_422_shape(): void
    {
        $cases = [
            'missing' => [],
            'not a file' => ['file' => 'text'],
            'over 5 MB' => ['file' => UploadedFile::fake()->create('big.csv', 5121)],
            'refused by PHP' => ['file' => new UploadedFile($this->fixture('initial'), 'big.csv', null, UPLOAD_ERR_INI_SIZE, true)],
        ];

        foreach ($cases as $name => $payload) {
            foreach ([self::PREVIEW, self::IMPORTS] as $url) {
                // No Accept header: still JSON, never a redirect.
                $response = $this->post($url, $payload);
                $this->assertSame(422, $response->status(), $name);
                $this->assertNull($response->json('errors.0.line'), $name);
                $this->assertSame(['line', 'message'], array_keys($response->json('errors.0')), $name);
                $this->assertNotEmpty($response->json('message'), $name);
            }
        }

        $this->send(self::IMPORTS, $this->fixture('initial'), ['force' => 'maybe'])->assertUnprocessable()
            ->assertJsonPath('errors.0.line', null);
        $this->send(self::IMPORTS, $this->fixture('initial'), ['expected_state' => ['x']])->assertUnprocessable()
            ->assertJsonPath('errors.0.line', null);
        $this->assertDatabaseCount('partner_reports', 0);
    }

    public function test_a_body_over_the_post_limit_is_a_json_413(): void
    {
        $this->call('POST', self::IMPORTS, server: ['CONTENT_LENGTH' => (string) (1024 ** 3)])
            ->assertStatus(413)
            ->assertHeader('content-type', 'application/json');
    }

    private function token(string $path): string
    {
        return $this->send(self::PREVIEW, $path)->assertOk()->json('data.state_token');
    }

    private function send(string $url, string $path, array $fields = []): TestResponse
    {
        $name = str_ends_with($path, '.csv') ? basename($path) : 'report.csv';

        return $this->post($url, ['file' => new UploadedFile($path, $name, null, null, true)] + $fields, ['Accept' => 'application/json']);
    }
}
