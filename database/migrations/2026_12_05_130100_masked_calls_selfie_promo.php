<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('call_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ride_id')->index();
            $table->unsignedBigInteger('caller_user_id')->index();
            $table->unsignedBigInteger('callee_user_id')->index();
            $table->string('caller_role', 10);
            $table->string('provider', 30);
            $table->string('provider_call_id')->nullable();
            $table->string('masked_number', 30)->nullable();
            $table->string('status', 20)->default('started');
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
        });

        Schema::table('rides', function (Blueprint $table) {
            $table->string('promo_code', 40)->nullable()->after('offered_fare');
            $table->decimal('promo_discount', 10, 2)->nullable()->after('promo_code');
        });

        Schema::table('drivers', function (Blueprint $table) {
            $table->string('selfie_path')->nullable();
            $table->string('selfie_status', 20)->nullable();
            $table->timestamp('selfie_submitted_at')->nullable();
            $table->timestamp('selfie_reviewed_at')->nullable();
            $table->unsignedBigInteger('selfie_reviewed_by')->nullable();
            $table->string('selfie_rejection_reason', 300)->nullable();
            $table->timestamp('selfie_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('call_sessions');

        Schema::table('rides', function (Blueprint $table) {
            $table->dropColumn(['promo_code', 'promo_discount']);
        });

        Schema::table('drivers', function (Blueprint $table) {
            $table->dropColumn([
                'selfie_path', 'selfie_status', 'selfie_submitted_at', 'selfie_reviewed_at',
                'selfie_reviewed_by', 'selfie_rejection_reason', 'selfie_expires_at',
            ]);
        });
    }
};
