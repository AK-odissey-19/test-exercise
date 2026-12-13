<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** What consumers saw on SQLite: integer sums, unassigned (null campaign) first. */
class PartnerSummaryContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_response_bytes_keep_key_order_integer_types_and_null_campaign_first(): void
    {
        $this->row('legacy', 'B', 202, 1, 1, 100);
        $this->row('legacy', 'A', 7, 4, 1, 1250);
        $this->row('legacy', 'A2', 7, 1, 0, -50);
        $this->row('legacy', 'U', null, 2, 0, -75);
        $this->row('someone_else', 'A', 7, 100, 100, 100);

        $response = $this->get('/reports/partners-summary?partner=legacy&day=2026-06-02')->assertOk();

        $this->assertSame(
            '{"data":[{"campaign":null,"registrations":2,"first_deposits":0,"commission_minor":-75},'
            .'{"campaign":7,"registrations":5,"first_deposits":1,"commission_minor":1200},'
            .'{"campaign":202,"registrations":1,"first_deposits":1,"commission_minor":100}]}',
            $response->getContent(),
        );
    }

    /** PostgreSQL raises on these; SQLite matched nothing. */
    public function test_filters_that_can_match_nothing_still_return_an_empty_list(): void
    {
        $this->row('legacy', 'A', 7, 4, 1, 1250);

        foreach (['partner=legacy&day=0000-01-01', 'partner=%ff&day=2026-06-02', 'partner=legacy%00x&day=2026-06-02'] as $query) {
            $response = $this->get("/reports/partners-summary?$query", ['Accept' => 'application/json']);

            $this->assertSame(200, $response->status(), $query);
            $this->assertSame('{"data":[]}', $response->getContent(), $query);
        }
    }

    private function row(string $partner, string $code, ?int $campaign, int $registrations, int $firstDeposits, int $commission): void
    {
        DB::table('partner_reports')->insert([
            'partner' => $partner, 'day' => '2026-06-02', 'code' => $code, 'campaign' => $campaign,
            'registrations' => $registrations, 'first_deposits' => $firstDeposits, 'commission_minor' => $commission,
        ]);
    }
}
