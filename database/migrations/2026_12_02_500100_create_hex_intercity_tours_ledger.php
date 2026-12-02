<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Additive only: new tables, nothing existing is changed. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hex_surge_overrides', function (Blueprint $t) {
            $t->id();
            $t->string('cell', 32)->unique();
            $t->decimal('multiplier', 4, 2);
            $t->timestamp('expires_at')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('intercity_trips', function (Blueprint $t) {
            $t->id();
            $t->foreignId('intercity_route_id')->constrained('intercity_routes')->cascadeOnDelete();
            $t->foreignId('driver_id')->constrained('drivers')->cascadeOnDelete();
            $t->timestamp('departs_at');
            $t->unsignedSmallInteger('seats_total');
            $t->unsignedSmallInteger('seats_booked')->default(0);
            $t->decimal('price_per_seat', 10, 2);
            $t->unsignedSmallInteger('parcel_slots')->default(0);
            $t->unsignedSmallInteger('parcels_booked')->default(0);
            $t->decimal('parcel_price', 10, 2)->default(0);
            $t->string('status', 16)->default('open'); // open | completed | cancelled
            $t->timestamps();
            $t->index(['status', 'departs_at']);
        });

        Schema::create('intercity_bookings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('intercity_trip_id')->constrained('intercity_trips')->cascadeOnDelete();
            $t->foreignId('rider_id')->constrained('users')->cascadeOnDelete();
            $t->string('kind', 8); // seat | parcel
            $t->unsignedSmallInteger('quantity')->default(1);
            $t->decimal('price', 10, 2);
            $t->string('payment_method', 16);
            $t->string('status', 16)->default('confirmed'); // confirmed | cancelled | completed
            $t->string('receiver_name')->nullable();
            $t->string('receiver_phone', 32)->nullable();
            $t->string('parcel_description')->nullable();
            $t->decimal('parcel_weight_kg', 6, 1)->nullable();
            $t->timestamp('cancelled_at')->nullable();
            $t->timestamps();
            $t->index(['rider_id', 'status']);
        });

        Schema::create('tour_packages', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('name_ar')->nullable();
            $t->text('description')->nullable();
            $t->string('type', 16); // fixed_route | hourly
            $t->foreignId('vehicle_type_id')->constrained()->cascadeOnDelete();
            $t->string('vehicle_spec')->nullable();
            $t->decimal('fixed_price', 10, 2)->nullable();
            $t->decimal('price_per_hour', 10, 2)->nullable();
            $t->unsignedSmallInteger('min_hours')->default(2);
            $t->unsignedSmallInteger('max_hours')->default(12);
            $t->unsignedSmallInteger('min_advance_hours')->default(12);
            $t->unsignedSmallInteger('max_passengers')->default(4);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('tour_bookings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tour_package_id')->constrained('tour_packages')->cascadeOnDelete();
            $t->foreignId('rider_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('driver_id')->nullable()->constrained('drivers')->nullOnDelete();
            $t->timestamp('starts_at');
            $t->unsignedSmallInteger('hours')->nullable();
            $t->unsignedSmallInteger('passengers')->default(1);
            $t->string('pickup_address');
            $t->string('notes')->nullable();
            $t->decimal('price', 10, 2);
            $t->string('payment_method', 16);
            $t->string('status', 16)->default('requested'); // requested | confirmed | completed | cancelled
            $t->timestamps();
            $t->index(['rider_id', 'status']);
        });

        Schema::create('ledger_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('code', 64)->unique(); // e.g. cash_with_drivers, platform_revenue, driver:12
            $t->string('type', 12); // asset | liability | revenue | expense
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('journal_entries', function (Blueprint $t) {
            $t->id();
            $t->string('idempotency_key', 100)->unique();
            $t->string('description');
            $t->string('reference_type', 40)->nullable();
            $t->unsignedBigInteger('reference_id')->nullable();
            $t->timestamps();
        });

        Schema::create('journal_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('journal_entry_id')->constrained('journal_entries')->cascadeOnDelete();
            $t->foreignId('ledger_account_id')->constrained('ledger_accounts');
            $t->decimal('debit', 14, 2)->default(0);
            $t->decimal('credit', 14, 2)->default(0);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['journal_lines', 'journal_entries', 'ledger_accounts', 'tour_bookings', 'tour_packages', 'intercity_bookings', 'intercity_trips', 'hex_surge_overrides'] as $tb) {
            Schema::dropIfExists($tb);
        }
    }
};
