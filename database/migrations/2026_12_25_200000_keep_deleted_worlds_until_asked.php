<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Worlds an admin chose to keep when deleting the server (#6755): no `delete_after`, so nothing
 * but an admin ever removes them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deleted_worlds', function (Blueprint $table): void {
            $table->dateTime('delete_after')->nullable()->change();
        });
    }

    /**
     * Not back to required: that would need a date for worlds that were promised to stay.
     */
    public function down(): void {}
};
