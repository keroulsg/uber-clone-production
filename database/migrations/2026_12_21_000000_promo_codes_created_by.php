<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who created a promo code. Additive and nullable: existing codes keep working with no creator.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('promo_codes', 'created_by')) {
            return;
        }

        Schema::table('promo_codes', function (Blueprint $table) {
            $table->foreignId('created_by')->nullable()->after('is_active')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('promo_codes', 'created_by')) {
            return;
        }

        Schema::table('promo_codes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
        });
    }
};
