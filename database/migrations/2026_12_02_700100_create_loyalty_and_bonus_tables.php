<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only points ledger. A balance is the sum of rows; nothing is ever edited or deleted.
        Schema::create('loyalty_points', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('role', 8); // rider | captain
            $t->integer('points'); // signed
            $t->string('kind', 10); // earn | expire | adjust
            $t->string('note', 160)->nullable();
            $t->foreignId('ride_id')->nullable()->constrained('rides')->nullOnDelete();
            $t->string('idempotency_key', 120)->unique();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['user_id', 'role', 'created_at']);
        });

        Schema::create('bonus_rules', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80);
            $t->string('name_ar', 80)->nullable();
            $t->string('period', 8); // daily | weekly
            $t->unsignedSmallInteger('target_trips');
            $t->decimal('reward_amount', 10, 2); // EGP, credited against the captain's commission debt
            $t->string('peak_start', 5)->nullable(); // HH:MM Cairo time; only trips picked up inside the window count
            $t->string('peak_end', 5)->nullable();
            $t->unsignedSmallInteger('streak_days')->nullable(); // when set: N consecutive days with at least one trip
            $t->decimal('min_rating', 3, 2)->nullable();
            $t->decimal('min_acceptance_rate', 5, 2)->nullable();
            $t->boolean('is_active')->default(false);
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable();
            $t->timestamps();
        });

        Schema::create('driver_bonus_awards', function (Blueprint $t) {
            $t->id();
            $t->foreignId('bonus_rule_id')->constrained('bonus_rules')->cascadeOnDelete();
            $t->foreignId('driver_id')->constrained()->cascadeOnDelete();
            $t->string('period_key', 40);
            $t->decimal('amount', 10, 2);
            $t->unsignedSmallInteger('trips_counted');
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['bonus_rule_id', 'driver_id', 'period_key']); // no double award, ever
            $t->index(['driver_id', 'created_at']);
        });

        Schema::table('rides', function (Blueprint $t) {
            $t->decimal('loyalty_discount_pct', 5, 2)->nullable();
            $t->decimal('loyalty_discount_cap', 8, 2)->nullable();
            $t->decimal('loyalty_discount', 8, 2)->nullable(); // final EGP amount, set at completion
        });
        Schema::table('drivers', function (Blueprint $t) {
            $t->unsignedTinyInteger('loyalty_tier')->default(0); // rank for dispatch tie-breaks
        });

        $now = now();
        $rows = [
            ['Daily 8 trips', 'ثمان رحلات في اليوم', 'daily', 8, 40, null, null, null, 4.5, 70],
            ['Daily 12 trips', 'اثنتا عشرة رحلة في اليوم', 'daily', 12, 80, null, null, null, 4.5, 70],
            ['Weekly 40 trips', 'أربعون رحلة في الأسبوع', 'weekly', 40, 250, null, null, null, 4.5, 70],
            ['Weekly 70 trips', 'سبعون رحلة في الأسبوع', 'weekly', 70, 500, null, null, null, 4.6, 75],
            ['Evening peak 5 trips', 'ذروة المساء خمس رحلات', 'daily', 5, 30, '17:00', '21:00', null, 4.5, 70],
            ['5-day streak', 'خمسة أيام متتالية', 'daily', 1, 60, null, null, 5, 4.5, 70],
        ];
        foreach ($rows as [$n, $ar, $p, $target, $reward, $ps, $pe, $streak, $rating, $acc]) {
            DB::table('bonus_rules')->insert([
                'name' => $n, 'name_ar' => $ar, 'period' => $p, 'target_trips' => $target, 'reward_amount' => $reward,
                'peak_start' => $ps, 'peak_end' => $pe, 'streak_days' => $streak, 'min_rating' => $rating,
                'min_acceptance_rate' => $acc, 'is_active' => false, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('drivers', fn (Blueprint $t) => $t->dropColumn('loyalty_tier'));
        Schema::table('rides', fn (Blueprint $t) => $t->dropColumn(['loyalty_discount_pct', 'loyalty_discount_cap', 'loyalty_discount']));
        Schema::dropIfExists('driver_bonus_awards');
        Schema::dropIfExists('bonus_rules');
        Schema::dropIfExists('loyalty_points');
    }
};
