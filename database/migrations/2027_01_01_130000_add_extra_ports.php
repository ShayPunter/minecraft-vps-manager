<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ports the VPS's firewall opens next to Minecraft's own (#7212). Null = none.
        Schema::table('servers', function (Blueprint $table) {
            $table->string('extra_ports')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn('extra_ports');
        });
    }
};
