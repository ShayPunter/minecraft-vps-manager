<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Starting over (#6571): the software settings a server had with this world, to put both back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('world_archives', function (Blueprint $table): void {
            $table->json('settings')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('world_archives', function (Blueprint $table): void {
            $table->dropColumn('settings');
        });
    }
};
