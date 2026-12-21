<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credit a rider earns when a cancellation fee is split: the platform's half is kept for him and
 * spent on a later ride. Every row says where it came from, so the balance is always explainable.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rider_credits')) {
            return;
        }

        Schema::create('rider_credits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->index()->constrained('users')->cascadeOnDelete();
            $table->decimal('amount', 10, 2);
            $table->string('source', 40)->default('cancellation_fee');
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('note')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->unsignedBigInteger('used_ride_id')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'used_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rider_credits');
    }
};
