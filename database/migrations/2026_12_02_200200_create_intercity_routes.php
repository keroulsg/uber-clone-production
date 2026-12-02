<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intercity_routes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('origin_area_id')->constrained('service_areas')->cascadeOnDelete();
            $table->string('destination_name');
            $table->string('destination_governorate')->nullable();
            $table->decimal('destination_latitude', 10, 7);
            $table->decimal('destination_longitude', 10, 7);
            $table->foreignId('vehicle_type_id')->constrained()->cascadeOnDelete();
            $table->decimal('distance_km', 8, 1)->nullable();
            $table->decimal('price', 10, 2); // fixed price for the whole trip
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['origin_area_id', 'destination_name', 'vehicle_type_id'], 'intercity_route_unique');
        });

        Schema::table('rides', function (Blueprint $table) {
            $table->string('trip_type', 12)->default('local'); // local | intercity
            $table->foreignId('intercity_route_id')->nullable()->constrained('intercity_routes')->nullOnDelete();
        });

        Schema::table('drivers', function (Blueprint $table) {
            $table->boolean('accepts_intercity')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('drivers', fn (Blueprint $t) => $t->dropColumn('accepts_intercity'));
        Schema::table('rides', function (Blueprint $t) {
            $t->dropConstrainedForeignId('intercity_route_id');
            $t->dropColumn('trip_type');
        });
        Schema::dropIfExists('intercity_routes');
    }
};
