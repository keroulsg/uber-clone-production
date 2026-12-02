<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            // What the rider proposed in negotiated mode. agreed_fare stays null until a bid is picked.
            $table->decimal('offered_fare', 10, 2)->nullable();
        });

        Schema::create('ride_bids', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ride_id')->constrained()->cascadeOnDelete();
            $table->foreignId('driver_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 10, 2);
            $table->string('kind', 12); // accept (rider's price) | counter
            $table->string('status', 12)->default('pending'); // pending | selected | rejected | expired
            $table->timestamps();

            $table->unique(['ride_id', 'driver_id']);
            $table->index(['ride_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ride_bids');
        Schema::table('rides', fn (Blueprint $table) => $table->dropColumn('offered_fare'));
    }
};
