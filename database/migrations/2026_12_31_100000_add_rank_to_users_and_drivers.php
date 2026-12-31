<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The rank code each account currently holds, and when it last changed.
 *
 * The rank itself is computed from completed trips (RankService); this column is
 * the stored answer so lists, reports and the admin panel can read it without
 * recounting. It is written on every completed trip and can be rebuilt at any
 * time from the rides table, so it is safe to add and safe to drop.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('rank_code', 32)->nullable()->after('id');
            $t->timestamp('rank_updated_at')->nullable()->after('rank_code');
        });

        Schema::table('drivers', function (Blueprint $t) {
            $t->string('rank_code', 32)->nullable()->after('id');
            $t->timestamp('rank_updated_at')->nullable()->after('rank_code');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn(['rank_code', 'rank_updated_at']);
        });

        Schema::table('drivers', function (Blueprint $t) {
            $t->dropColumn(['rank_code', 'rank_updated_at']);
        });
    }
};
