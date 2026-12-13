<?php

use App\Http\Controllers\NorthbankReportController;
use Illuminate\Support\Facades\Route;

// No authentication: the application has none, this is for local demonstration.
Route::post('/partners/northbank/preview', [NorthbankReportController::class, 'preview']);
Route::post('/partners/northbank/imports', [NorthbankReportController::class, 'import']);
