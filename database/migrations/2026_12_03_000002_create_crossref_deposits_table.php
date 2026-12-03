<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Riwayat setiap percobaan deposit metadata edisi ke Crossref. Status `submitted` berarti Crossref
     * menerima berkas (HTTP 2xx); hasil pemrosesan akhirnya dikirim Crossref ke email depositor.
     */
    public function up(): void
    {
        Schema::create('crossref_deposits', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('issue_id', 26)->index();
            $table->string('batch_id', 100)->unique();
            $table->string('status', 20); // submitted | failed
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('doi_count')->default(0);
            $table->boolean('test_mode')->default(true);
            $table->text('response_excerpt')->nullable();
            $table->dateTime('submitted_at', 6)->nullable();
            $table->timestamps(6);

            $table->foreign('issue_id')->references('id')->on('issues')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crossref_deposits');
    }
};
