<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('instapay_confirmations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('ride_id')->unique()->constrained('rides')->cascadeOnDelete();
            $t->foreignId('rider_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('driver_id')->constrained('drivers')->cascadeOnDelete();
            $t->decimal('amount', 10, 2);
            $t->string('payee_number', 60); // snapshot of the captain's number at the time of the trip
            $t->string('status', 20)->default('awaiting'); // awaiting | rider_paid | confirmed | disputed | resolved_paid | resolved_unpaid
            $t->timestamp('rider_paid_at')->nullable();
            $t->string('reference', 60)->nullable(); // optional InstaPay transaction reference typed by the rider
            $t->string('proof_path')->nullable();
            $t->string('proof_hash', 64)->nullable()->index();
            $t->timestamp('captain_confirmed_at')->nullable();
            $t->string('disputed_by', 10)->nullable(); // rider | captain
            $t->string('dispute_reason', 500)->nullable();
            $t->timestamp('disputed_at')->nullable();
            $t->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('resolved_at')->nullable();
            $t->string('resolution_note', 500)->nullable();
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instapay_confirmations');
    }
};
