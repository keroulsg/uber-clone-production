<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Women's mode and family rides.
 *
 * A rider can ask for a female captain. Nothing is ever assigned to a male captain without
 * her explicit consent, and a captain only serves women's mode after an admin approves her.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            $table->timestamp('women_mode_approved_at')->nullable();
            $table->unsignedBigInteger('women_mode_approved_by')->nullable();
            $table->boolean('has_child_seat')->default(false);
            $table->string('child_seat_type', 20)->nullable();
        });

        Schema::table('rides', function (Blueprint $table) {
            $table->boolean('women_mode')->default(false);
            $table->boolean('male_captain_consent')->default(false);
            $table->string('gender_match_state', 24)->nullable();
            $table->timestamp('consent_requested_at')->nullable();
            $table->boolean('with_children')->default(false);
            $table->unsignedTinyInteger('child_count')->nullable();
            $table->boolean('child_seat_required')->default(false);
            $table->index(['women_mode', 'gender_match_state'], 'rides_women_mode_state_index');
        });
    }

    public function down(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            $table->dropIndex('rides_women_mode_state_index');
            $table->dropColumn(['women_mode', 'male_captain_consent', 'gender_match_state', 'consent_requested_at', 'with_children', 'child_count', 'child_seat_required']);
        });

        Schema::table('drivers', function (Blueprint $table) {
            $table->dropColumn(['women_mode_approved_at', 'women_mode_approved_by', 'has_child_seat', 'child_seat_type']);
        });
    }
};
