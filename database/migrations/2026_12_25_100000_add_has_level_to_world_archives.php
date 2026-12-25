<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether an uploaded or imported archive holds a level.dat (#6731); null = not known.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('world_archives', function (Blueprint $table): void {
            $table->boolean('has_level')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('world_archives', function (Blueprint $table): void {
            $table->dropColumn('has_level');
        });
    }
};
