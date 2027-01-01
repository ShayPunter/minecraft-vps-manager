<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * New email addresses that wait for the link sent to them (#7179).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_changes', function (Blueprint $table): void {
            $table->id();
            // One per account: asking again takes the earlier one's place.
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->string('token_hash', 64)->unique();
            $table->dateTime('expires_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_changes');
    }
};
