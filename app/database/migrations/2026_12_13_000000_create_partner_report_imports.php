<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('partner_report_imports', function (Blueprint $table) {
            $table->id();
            $table->string('partner');
            $table->string('file_name');
            $table->char('file_sha256', 64); // of the parsed rows, not of the bytes
            $table->integer('row_count');
            $table->boolean('forced');
            $table->timestampTz('imported_at');
        });

        // Every content a day has been delivered with: the history that exposes an old file.
        Schema::create('partner_report_day_hashes', function (Blueprint $table) {
            $table->string('partner');
            $table->date('day');
            $table->char('day_sha256', 64); // of the day's parsed rows
            $table->primary(['partner', 'day', 'day_sha256']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_report_day_hashes');
        Schema::dropIfExists('partner_report_imports');
    }
};
