<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One-time links to choose a password (#6768), instead of a password an admin made up.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('password_links', function (Blueprint $table): void {
            $table->id();
            // One link per account: a new one takes the old one's place.
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->dateTime('expires_at');
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table): void {
            // Made by an admin and no password chosen yet: nobody can log in with it.
            $table->boolean('awaiting_password')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('awaiting_password');
        });

        Schema::dropIfExists('password_links');
    }
};
