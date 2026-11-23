<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Employment percentages typed as whole numbers (50) before the form converted them are stored as decimals (0.50). */
    public function up(): void
    {
        foreach (['employments' => ['bonus_target_pct', 'retirement_deferral_pct', 'employer_match_pct'], 'employment_roles' => ['bonus_target_pct'],
            'equity_exit_models' => ['below_hurdle_vesting']] as $table => $cols) {
            foreach ($cols as $col) {
                DB::table($table)->where($col, '>', 1)->update([$col => DB::raw("{$col} / 100")]);
            }
        }
    }

    public function down(): void {}
};
