<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Free-text logistics information for a trip, beside the logistics picked
     * from the list: anything not on the list, and details copied from the
     * paper requisition.
     */
    public function up(): void
    {
        Schema::table('trips', function (Blueprint $table) {
            $table->text('logistics_details')->nullable()->after('remarks');
        });
    }

    public function down(): void
    {
        Schema::table('trips', function (Blueprint $table) {
            $table->dropColumn('logistics_details');
        });
    }
};
