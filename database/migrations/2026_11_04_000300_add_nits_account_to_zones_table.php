<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The vendor (NITS) account and API URL that serve this zone's trackers.
     * The vendor only returns data for devices that belong to the account, so
     * each zone needs its own (docs/MOBILE_APP_PLAN.md §4A.13).
     */
    public function up(): void
    {
        Schema::table('zones', function (Blueprint $table) {
            $table->string('nits_user_name', 100)->nullable()->after('code');
            $table->string('nits_api_url', 255)->nullable()->after('nits_user_name');
        });
    }

    public function down(): void
    {
        Schema::table('zones', function (Blueprint $table) {
            $table->dropColumn(['nits_user_name', 'nits_api_url']);
        });
    }
};
