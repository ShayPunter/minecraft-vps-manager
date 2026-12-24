<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The type a run's VPS was made with (#6744): the server's own type can be changed while it runs,
 * and that only counts from the next start.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_runs', function (Blueprint $table): void {
            $table->string('server_type', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('server_runs', function (Blueprint $table): void {
            $table->dropColumn('server_type');
        });
    }
};
