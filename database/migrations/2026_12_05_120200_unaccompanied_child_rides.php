<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A child travelling alone: who the passenger is, the handover codes the captain must
 * collect at each end, and the stop the captain must ask for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            $table->boolean('unaccompanied_child')->default(false)->after('child_seat_required');
            $table->string('child_passenger_name', 60)->nullable()->after('unaccompanied_child');
            $table->unsignedTinyInteger('child_passenger_age')->nullable()->after('child_passenger_name');
            $table->string('pickup_code', 8)->nullable()->after('child_passenger_age');
            $table->string('dropoff_code', 8)->nullable()->after('pickup_code');
            $table->timestamp('pickup_code_verified_at')->nullable()->after('dropoff_code');
            $table->timestamp('dropoff_code_verified_at')->nullable()->after('pickup_code_verified_at');
            $table->string('stop_request_state', 20)->nullable()->after('dropoff_code_verified_at');
            $table->string('stop_request_reason', 200)->nullable()->after('stop_request_state');
            $table->timestamp('stop_requested_at')->nullable()->after('stop_request_reason');
            $table->timestamp('stop_decided_at')->nullable()->after('stop_requested_at');
            $table->index('unaccompanied_child');
        });
    }

    public function down(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            $table->dropIndex(['unaccompanied_child']);
            $table->dropColumn([
                'unaccompanied_child',
                'child_passenger_name',
                'child_passenger_age',
                'pickup_code',
                'dropoff_code',
                'pickup_code_verified_at',
                'dropoff_code_verified_at',
                'stop_request_state',
                'stop_request_reason',
                'stop_requested_at',
                'stop_decided_at',
            ]);
        });
    }
};
