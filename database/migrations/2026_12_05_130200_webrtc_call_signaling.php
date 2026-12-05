<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The call session becomes a WebRTC signaling channel: offer, answer and ICE candidates. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('call_sessions', function (Blueprint $table) {
            $table->string('kind', 20)->default('webrtc_voice')->after('caller_role');
            $table->json('offer')->nullable()->after('provider_call_id');
            $table->json('answer')->nullable()->after('offer');
            $table->json('ice_caller')->nullable()->after('answer');
            $table->json('ice_callee')->nullable()->after('ice_caller');
        });
    }

    public function down(): void
    {
        Schema::table('call_sessions', function (Blueprint $table) {
            $table->dropColumn(['kind', 'offer', 'answer', 'ice_caller', 'ice_callee']);
        });
    }
};
