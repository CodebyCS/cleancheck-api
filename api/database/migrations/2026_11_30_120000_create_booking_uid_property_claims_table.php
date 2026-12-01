<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_uid_property_claims', function (Blueprint $table) {
            $table->string('external_uid')->primary();
            $table->unsignedBigInteger('property_id')->nullable()->index();
            $table->boolean('has_conflicting_properties')->default(false);
        });

        // Keep legacy bookings intact. A UID already present under several properties is
        // marked ambiguous so imports cannot silently pick one owner or move any records.
        $legacyClaims = DB::table('bookings')
            ->join('booking_sources', 'booking_sources.id', '=', 'bookings.booking_source_id')
            ->select('bookings.external_uid')
            ->selectRaw('MIN(booking_sources.property_id) as property_id')
            ->selectRaw('COUNT(DISTINCT booking_sources.property_id) as property_count')
            ->groupBy('bookings.external_uid')
            ->orderBy('bookings.external_uid')
            ->cursor();

        foreach ($legacyClaims as $claim) {
            DB::table('booking_uid_property_claims')->insert([
                'external_uid' => $claim->external_uid,
                'property_id' => (int) $claim->property_count === 1 ? $claim->property_id : null,
                'has_conflicting_properties' => (int) $claim->property_count > 1,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_uid_property_claims');
    }
};
