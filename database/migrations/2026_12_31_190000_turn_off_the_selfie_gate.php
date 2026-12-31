<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The owner's decision: a captain works without being photographed.
 *
 * Two settings had to agree before a captain was refused the online switch:
 * `selfie_check_required` (is the selfie asked at all) and `selfie_blocks_online`
 * (does a missing one stop him). Both are set off here, so an install that had
 * them on stops gating the shift after this runs. The selfie screen stays in the
 * app; flipping either setting back on in the admin panel brings the card back
 * without a deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }

        foreach (['selfie_check_required', 'selfie_blocks_online'] as $key) {
            DB::table('settings')->updateOrInsert(
                ['key' => $key],
                ['value' => '0', 'updated_at' => now(), 'created_at' => now()],
            );
        }

        Cache::forget('settings:all');
    }

    public function down(): void
    {
        // Nothing to restore: the previous value was an operator choice, not schema.
    }
};
