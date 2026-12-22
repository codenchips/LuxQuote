<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('special_order_codes')
            ->where('normalised_code', 'NOOFFER')
            ->update(['show_on_quotes' => true]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Preserve any subsequent changes to the setting when rolling back.
    }
};
