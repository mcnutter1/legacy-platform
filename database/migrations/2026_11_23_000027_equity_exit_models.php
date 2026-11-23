<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('equity_tranches', function (Blueprint $t) {
            $t->decimal('strike_price', 24, 8)->nullable();
        });

        Schema::create('equity_exit_models', function (Blueprint $t) {
            $t->root();
            $t->string('company_name');
            $t->money('invested_capital');
            $t->decimal('entry_share_price', 24, 8)->nullable();
            $t->money('net_debt');
            $t->money('arr');
            $t->date('arr_as_of')->nullable();
            $t->json('arr_plan')->nullable();
            $t->decimal('revenue_multiple', 12, 4)->nullable();
            $t->money('company_value');
            $t->decimal('performance_hurdle_moic', 12, 4)->nullable();
            $t->decimal('below_hurdle_vesting', 8, 4)->nullable();
            $t->date('expected_exit_on')->nullable();
            $t->text('notes')->nullable();
            $t->tracking();
        });
    }

    public function down(): void {}
};
