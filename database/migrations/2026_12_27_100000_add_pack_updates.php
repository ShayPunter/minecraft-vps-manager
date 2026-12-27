<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Safe modpack updates (#7095): the pack a server's next start puts under its saved world, and
 * the files admins changed in the file manager, since a new pack replaces those.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->json('updating_pack')->nullable();
            $table->json('edited_files')->nullable();
        });

        Schema::table('server_runs', function (Blueprint $table): void {
            $table->json('update_pack')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn(['updating_pack', 'edited_files']);
        });

        Schema::table('server_runs', function (Blueprint $table): void {
            $table->dropColumn('update_pack');
        });
    }
};
