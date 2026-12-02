<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('referral_code', 12)->nullable()->unique();
        });

        Schema::create('referrals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referrer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('referred_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('status', 12)->default('pending'); // pending | qualified | rewarded
            $table->foreignId('qualified_ride_id')->nullable()->constrained('rides')->nullOnDelete();
            $table->decimal('reward_amount', 10, 2)->nullable();
            $table->timestamp('qualified_at')->nullable();
            $table->timestamp('rewarded_at')->nullable();
            $table->foreignId('rewarded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['referrer_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referrals');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('referral_code'));
    }
};
