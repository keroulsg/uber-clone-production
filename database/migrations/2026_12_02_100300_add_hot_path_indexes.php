<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            $table->index(['status', 'created_at'], 'rides_status_created_idx');
            $table->index(['driver_id', 'status'], 'rides_driver_status_idx');
            $table->index(['rider_id', 'status'], 'rides_rider_status_idx');
        });
        Schema::table('ride_driver_offers', function (Blueprint $table) {
            $table->index(['ride_id', 'status'], 'offers_ride_status_idx');
            $table->index(['driver_id', 'status'], 'offers_driver_status_idx');
        });
        Schema::table('driver_debts', function (Blueprint $table) {
            $table->index(['driver_id', 'paid_at'], 'debts_driver_paid_idx');
        });
        Schema::table('drivers', function (Blueprint $table) {
            $table->index(['is_online', 'status'], 'drivers_online_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            $table->dropIndex('rides_status_created_idx');
            $table->dropIndex('rides_driver_status_idx');
            $table->dropIndex('rides_rider_status_idx');
        });
        Schema::table('ride_driver_offers', function (Blueprint $table) {
            $table->dropIndex('offers_ride_status_idx');
            $table->dropIndex('offers_driver_status_idx');
        });
        Schema::table('driver_debts', function (Blueprint $table) {
            $table->dropIndex('debts_driver_paid_idx');
        });
        Schema::table('drivers', function (Blueprint $table) {
            $table->dropIndex('drivers_online_status_idx');
        });
    }
};
