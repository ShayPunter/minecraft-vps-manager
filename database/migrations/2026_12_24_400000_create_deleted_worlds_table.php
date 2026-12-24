<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The worlds of servers deleted "with their saved worlds" (#6559), kept for a while so there's a
 * way back. No foreign key to the server: that row is gone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deleted_worlds', function (Blueprint $table): void {
            $table->id();
            $table->string('server_name');
            $table->string('server_slug', 40);
            $table->string('label')->nullable();
            // The server's settings that go with this world, for "Restore as a new server".
            $table->json('server');
            // The world_archives row as it was.
            $table->string('path')->unique();
            $table->unsignedBigInteger('size');
            $table->json('archive');
            $table->dateTime('saved_at')->nullable();
            $table->dateTime('delete_after')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deleted_worlds');
    }
};
