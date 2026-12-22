<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The file manager's pending changes (#6116): what the next start does to the saved world's
 * files, in the order of their ids. Rows go once a stop has saved a world that has them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_file_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('action', 10);
            $table->text('path');
            $table->mediumText('contents')->nullable();
            $table->string('storage_path')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->char('sha256', 64)->nullable();
            // The world it was made for, and the run that last put it on a VPS.
            $table->unsignedBigInteger('world_archive_id')->nullable();
            $table->unsignedBigInteger('server_run_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_file_changes');
    }
};
