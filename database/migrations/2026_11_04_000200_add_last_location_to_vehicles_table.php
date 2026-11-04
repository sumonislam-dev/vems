<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Snapshot of the newest accepted position, so list and map views do not
     * need to query vehicle_locations (docs/MOBILE_APP_PLAN.md §4A.4).
     */
    public function up(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->decimal('last_latitude', 10, 7)->nullable()->after('tracker_device_number');
            $table->decimal('last_longitude', 10, 7)->nullable()->after('last_latitude');
            $table->dateTime('last_location_at')->nullable()->after('last_longitude');
            $table->decimal('last_speed_kmh', 6, 2)->nullable()->after('last_location_at');
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropColumn(['last_latitude', 'last_longitude', 'last_location_at', 'last_speed_kmh']);
        });
    }
};
