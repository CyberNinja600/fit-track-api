<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('service_provider_id')->nullable()->constrained('service_providers')->onDelete('cascade');
            $table->string('user_type')->default('member'); // fittrack_user, member, staff
            $table->json('roles')->nullable();
            $table->boolean('is_locked')->default(false);
            $table->unsignedBigInteger('created_by')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['service_provider_id']);
            $table->dropColumn(['service_provider_id', 'user_type', 'roles', 'is_locked', 'created_by']);
        });
    }
};
