<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Keep the first rating per ride and side; a double tap could have stored two.
        $dupes = DB::table('ratings')->select('ride_id', 'rater_type', DB::raw('MIN(id) as keep_id'))
            ->groupBy('ride_id', 'rater_type')->havingRaw('COUNT(*) > 1')->get();
        foreach ($dupes as $d) {
            DB::table('ratings')->where('ride_id', $d->ride_id)->where('rater_type', $d->rater_type)->where('id', '!=', $d->keep_id)->delete();
        }
        Schema::table('ratings', fn (Blueprint $t) => $t->unique(['ride_id', 'rater_type'], 'ratings_ride_side_unique'));
    }

    public function down(): void
    {
        Schema::table('ratings', fn (Blueprint $t) => $t->dropUnique('ratings_ride_side_unique'));
    }
};
