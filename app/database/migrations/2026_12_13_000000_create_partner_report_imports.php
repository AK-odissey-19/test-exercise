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
            $table->char('file_sha256', 64)->index(); // of the parsed rows, not of the bytes
            $table->integer('row_count');
            $table->boolean('forced');
            $table->timestampTz('imported_at');
        });

        Schema::create('partner_report_days', function (Blueprint $table) {
            $table->string('partner');
            $table->date('day');
            $table->foreignId('import_id')->constrained('partner_report_imports'); // last import that wrote the day
            $table->primary(['partner', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_report_days');
        Schema::dropIfExists('partner_report_imports');
    }
};
