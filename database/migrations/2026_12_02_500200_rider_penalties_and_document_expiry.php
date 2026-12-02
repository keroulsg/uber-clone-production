<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rider_penalties', function (Blueprint $t) {
            $t->id();
            $t->foreignId('rider_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('ride_id')->nullable()->constrained('rides')->nullOnDelete();
            $t->decimal('amount', 10, 2);
            $t->string('reason', 120);
            $t->string('status', 12)->default('pending'); // pending | collected | waived
            $t->timestamp('settled_at')->nullable();
            $t->timestamps();
            $t->index(['rider_id', 'status']);
        });

        Schema::table('drivers', function (Blueprint $t) {
            $t->date('license_expires_at')->nullable();
            $t->date('vehicle_registration_expires_at')->nullable();
            $t->date('insurance_expires_at')->nullable();
            $t->json('expiry_notices')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('drivers', fn (Blueprint $t) => $t->dropColumn(['license_expires_at', 'vehicle_registration_expires_at', 'insurance_expires_at', 'expiry_notices']));
        Schema::dropIfExists('rider_penalties');
    }
};
