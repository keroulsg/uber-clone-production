<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Is the captain still in the car?" A captain who has not moved for a long time on an active ride
 * is asked to confirm; if he does not answer, the office and the rider hear about it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            if (! Schema::hasColumn('rides', 'stationary_since')) {
                $table->timestamp('stationary_since')->nullable();
            }
            if (! Schema::hasColumn('rides', 'stationary_lat')) {
                $table->decimal('stationary_lat', 10, 7)->nullable();
            }
            if (! Schema::hasColumn('rides', 'stationary_lng')) {
                $table->decimal('stationary_lng', 10, 7)->nullable();
            }
            if (! Schema::hasColumn('rides', 'stationary_prompt_at')) {
                $table->timestamp('stationary_prompt_at')->nullable();
            }
            if (! Schema::hasColumn('rides', 'stationary_ack_at')) {
                $table->timestamp('stationary_ack_at')->nullable();
            }
            if (! Schema::hasColumn('rides', 'stationary_alert_at')) {
                $table->timestamp('stationary_alert_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            foreach (['stationary_since', 'stationary_lat', 'stationary_lng', 'stationary_prompt_at', 'stationary_ack_at', 'stationary_alert_at'] as $column) {
                if (Schema::hasColumn('rides', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
