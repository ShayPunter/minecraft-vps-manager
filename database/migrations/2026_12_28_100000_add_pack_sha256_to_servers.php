<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Optional: what the server pack's zip must be (#7193).
        Schema::table('servers', function (Blueprint $table) {
            $table->string('pack_sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn('pack_sha256');
        });
    }
};
