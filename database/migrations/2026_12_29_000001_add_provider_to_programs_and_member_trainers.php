<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('programs', function (Blueprint $table) {
            $table->foreignId('service_provider_id')->nullable()->constrained('service_providers')->cascadeOnDelete();
        });

        // Existing programs belong to their creator's provider.
        DB::table('programs')->update([
            'service_provider_id' => DB::raw('(select service_provider_id from users where users.id = programs.created_by)'),
        ]);

        Schema::create('member_trainers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('trainer_id')->constrained('users')->cascadeOnDelete();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
            $table->unique(['member_id', 'trainer_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_trainers');
        Schema::table('programs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('service_provider_id');
        });
    }
};
