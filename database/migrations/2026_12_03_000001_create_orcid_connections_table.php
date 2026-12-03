<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tautan akun SIRIDA dengan ORCID iD yang terverifikasi lewat OAuth 2.0.
     * Token akses tidak disimpan: scope /authenticate hanya dipakai sekali untuk membuktikan kepemilikan iD.
     */
    public function up(): void
    {
        Schema::create('orcid_connections', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->foreignUlid('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('orcid_id', 19)->unique();
            $table->text('display_name')->nullable();
            $table->dateTime('verified_at', 6);
            $table->timestamps(6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orcid_connections');
    }
};
