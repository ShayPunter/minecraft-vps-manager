<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An imported world (#6092: a zip the admin copied to storage themselves) has no SHA-256
 * until its first start works it out on the VPS, so the column may be empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('world_archives', function (Blueprint $table) {
            $table->char('sha256', 64)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Rows still waiting for their first start get a hash nothing can match, so the
        // next start refuses them rather than running an unchecked world.
        DB::table('world_archives')->whereNull('sha256')->update(['sha256' => str_repeat('0', 64)]);

        Schema::table('world_archives', function (Blueprint $table) {
            $table->char('sha256', 64)->nullable(false)->change();
        });
    }
};
