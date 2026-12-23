<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->json('business_units')->nullable();
        });
        Schema::table('projects', function (Blueprint $table): void {
            $table->string('business_unit', 20)->default('Lighting')->index();
        });
        DB::table('users')->whereNull('business_units')->update(['business_units' => json_encode(['Lighting'], JSON_THROW_ON_ERROR)]);
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn('business_unit');
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('business_units');
        });
    }
};
