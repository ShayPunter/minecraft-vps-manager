<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Crash handling while online (Shay, Nov 29: "I had a crash and it still reports as
        // it being online when its not"). App\Servers\CrashGuard sets these.
        Schema::table('server_runs', function (Blueprint $table) {
            // The first ping in a row that got no answer; null while Minecraft answers.
            $table->timestamp('unresponsive_since')->nullable();
            // Minecraft is coming back: systemd or the app restarted it during this outage.
            $table->timestamp('restarting_since')->nullable();
            // It answered again after a restart: the idle countdown starts over from here.
            $table->timestamp('recovered_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('server_runs', function (Blueprint $table) {
            $table->dropColumn(['unresponsive_since', 'restarting_since', 'recovered_at']);
        });
    }
};
