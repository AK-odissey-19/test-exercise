<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

// Keeps Laravel's default welcome route, so the stock ExampleTest passes.
Route::view('/', 'welcome');

Route::get('/reports/partners-summary', function (Request $request) {
    $filters = $request->validate([
        'partner' => ['required', 'string'],
        'day' => ['required', 'date_format:Y-m-d'],
    ]);

    // PostgreSQL raises on year 0 and on bytes that are not UTF-8 text; SQLite matched nothing
    // and consumers got an empty list.
    if (str_starts_with($filters['day'], '0000')
        || ! mb_check_encoding($filters['partner'], 'UTF-8')
        || str_contains($filters['partner'], "\0")) {
        return response()->json(['data' => []]);
    }

    $rows = DB::table('partner_reports')
        ->where($filters)
        ->select('campaign')
        // PostgreSQL returns SUM(bigint) as numeric (a string in PHP) and sorts NULL last;
        // the casts and NULLS FIRST keep the response consumers saw on SQLite.
        ->selectRaw('CAST(SUM(registrations) AS bigint) AS registrations, CAST(SUM(first_deposits) AS bigint) AS first_deposits, CAST(SUM(commission_minor) AS bigint) AS commission_minor')
        ->groupBy('campaign')
        ->orderByRaw('campaign ASC NULLS FIRST')
        ->get();

    return response()->json(['data' => $rows]);
});
