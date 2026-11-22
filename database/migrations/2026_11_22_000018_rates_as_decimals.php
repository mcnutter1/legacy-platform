<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Rates typed as percentages (6.75) before the form converted them are stored as decimals (0.0675). */
    public function up(): void
    {
        foreach (['interest_rate', 'rate_margin'] as $col) {
            DB::table('liabilities')->where($col, '>', 1)->update([$col => DB::raw("{$col} / 100")]);
        }
    }

    public function down(): void {}
};
