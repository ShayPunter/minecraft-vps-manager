<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Safe version updates (#6115): the update a server waits for, the one a run carries out, and
 * the archive from before it, which stays as the rollback point.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->string('updating_to', 40)->nullable();
            $table->unsignedSmallInteger('update_java_version')->nullable();
            $table->unsignedInteger('minecraft_build')->nullable();
        });

        Schema::table('server_runs', function (Blueprint $table): void {
            $table->string('update_to', 40)->nullable();
            $table->unsignedSmallInteger('update_java_version')->nullable();
            $table->unsignedInteger('install_build')->nullable();
            $table->string('update_state', 20)->nullable();
            $table->boolean('maintenance')->default(false);
        });

        Schema::table('world_archives', function (Blueprint $table): void {
            $table->timestamp('pinned_at')->nullable();
            $table->string('pinned_for', 40)->nullable();
            $table->string('software', 20)->nullable();
            $table->string('minecraft_version', 40)->nullable();
            $table->unsignedInteger('minecraft_build')->nullable();
            $table->unsignedSmallInteger('java_version')->nullable();
            $table->json('mods')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn(['updating_to', 'update_java_version', 'minecraft_build']);
        });

        Schema::table('server_runs', function (Blueprint $table): void {
            $table->dropColumn(['update_to', 'update_java_version', 'install_build', 'update_state', 'maintenance']);
        });

        Schema::table('world_archives', function (Blueprint $table): void {
            $table->dropColumn(['pinned_at', 'pinned_for', 'software', 'minecraft_version', 'minecraft_build', 'java_version', 'mods']);
        });
    }
};
