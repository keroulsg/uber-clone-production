<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * One wallet per user. Without this a firstOrCreate race can leave two wallets and split the balance.
 * If a database already has duplicates the index is skipped (never deletes money rows) and logged,
 * so an operator can merge them by hand first.
 */
return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('wallets')
            ->select('user_id')
            ->groupBy('user_id')
            ->havingRaw('count(*) > 1')
            ->pluck('user_id');

        if ($duplicates->isNotEmpty()) {
            Log::warning('wallets_unique_index_skipped', ['user_ids' => $duplicates->all()]);

            return;
        }

        Schema::table('wallets', function (Blueprint $table) {
            $table->unique('user_id', 'wallets_user_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasIndex('wallets', 'wallets_user_unique')) {
            return;
        }

        Schema::table('wallets', function (Blueprint $table) {
            $table->dropUnique('wallets_user_unique');
        });
    }
};
