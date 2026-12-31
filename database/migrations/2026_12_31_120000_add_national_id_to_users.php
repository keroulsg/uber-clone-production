<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The national ID is the identity key: one account per number, so the column is
 * unique. It is nullable at the database level because accounts that existed
 * before this column did cannot be given a number we do not know, and the API
 * requires it on every new registration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('national_id', 14)->nullable()->unique()->after('phone');
            $table->timestamp('national_id_verified_at')->nullable()->after('national_id');
            $table->json('name_parts')->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['national_id']);
            $table->dropColumn(['national_id', 'national_id_verified_at', 'name_parts']);
        });
    }
};
