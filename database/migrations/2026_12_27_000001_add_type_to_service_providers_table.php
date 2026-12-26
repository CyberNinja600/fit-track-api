<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('service_providers', function (Blueprint $table) {
            $table->string('type')->default('regular')->after('code');
        });

        DB::table('service_providers')
            ->where('code', 'FTRACK-FTK')
            ->update([
                'type' => 'fittrack_admin',
                'name' => 'FitTrack',
                'is_diet_enabled' => false,
                'is_billing_enabled' => false,
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('service_providers', function (Blueprint $table) {
            $table->dropColumn('type');
        });
    }
};
