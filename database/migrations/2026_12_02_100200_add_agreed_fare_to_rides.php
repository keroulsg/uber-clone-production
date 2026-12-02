<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            // The price the rider saw and accepted at booking. Payment uses it as is.
            $table->decimal('agreed_fare', 10, 2)->nullable();
            $table->string('fare_mode', 16)->default('fixed'); // fixed | negotiated | route
        });
    }

    public function down(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            $table->dropColumn(['agreed_fare', 'fare_mode']);
        });
    }
};
