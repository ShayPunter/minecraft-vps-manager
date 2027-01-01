<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The longest a server stays online, also with players on (#7837). Null = no limit.
        Schema::table('servers', function (Blueprint $table) {
            $table->unsignedSmallInteger('max_uptime_hours')->nullable();
        });

        // The limit admins were warned about for this run, so a changed limit warns again.
        Schema::table('server_runs', function (Blueprint $table) {
            $table->unsignedSmallInteger('max_uptime_alerted_hours')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn('max_uptime_hours');
        });
        Schema::table('server_runs', function (Blueprint $table) {
            $table->dropColumn('max_uptime_alerted_hours');
        });
    }
};
