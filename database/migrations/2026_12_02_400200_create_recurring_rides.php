<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_rides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rider_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('vehicle_type_id')->constrained('vehicle_types');
            $table->decimal('pickup_latitude', 10, 7);
            $table->decimal('pickup_longitude', 10, 7);
            $table->string('pickup_address', 500);
            $table->decimal('destination_latitude', 10, 7);
            $table->decimal('destination_longitude', 10, 7);
            $table->string('destination_address', 500);
            $table->string('payment_method', 16)->default('cash');
            $table->string('frequency', 8); // daily | weekly
            $table->json('weekdays')->nullable(); // 0 = Sunday .. 6 = Saturday, for weekly
            $table->string('time_of_day', 5); // HH:MM, Cairo time
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['is_active', 'rider_id']);
        });

        Schema::table('rides', function (Blueprint $table) {
            $table->foreignId('recurring_ride_id')->nullable()->constrained('recurring_rides')->nullOnDelete();
            // One generated ride per template and pickup time, even if the generator runs twice
            $table->unique(['recurring_ride_id', 'scheduled_at'], 'rides_recurring_slot_unique');
        });
    }

    public function down(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            $table->dropUnique('rides_recurring_slot_unique');
            $table->dropConstrainedForeignId('recurring_ride_id');
        });
        Schema::dropIfExists('recurring_rides');
    }
};
