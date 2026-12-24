<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Changing the software of a server with a saved world is an update too (#6553): what the next
 * start changes it to, and the version each saved world's own level.dat names.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->string('updating_software', 20)->nullable();
        });

        Schema::table('server_runs', function (Blueprint $table): void {
            $table->string('update_software', 20)->nullable();
        });

        Schema::table('world_archives', function (Blueprint $table): void {
            $table->string('world_version', 40)->nullable();
            $table->timestamp('version_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn('updating_software');
        });

        Schema::table('server_runs', function (Blueprint $table): void {
            $table->dropColumn('update_software');
        });

        Schema::table('world_archives', function (Blueprint $table): void {
            $table->dropColumn(['world_version', 'version_checked_at']);
        });
    }
};
