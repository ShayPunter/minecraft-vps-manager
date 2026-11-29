<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where to try when Hetzner has no room for the server type in its own location
        // (Shay, Nov 29: "if hetzner does not have an instance available in nuremberg I could
        // provision one in falkenstein instead"). A list of location names, tried in order.
        Schema::table('servers', function (Blueprint $table) {
            $table->json('fallback_locations')->nullable();
        });

        // Where each run's VPS was actually made (null for runs from before this).
        Schema::table('server_runs', function (Blueprint $table) {
            $table->string('location', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn('fallback_locations');
        });

        Schema::table('server_runs', function (Blueprint $table) {
            $table->dropColumn('location');
        });
    }
};
