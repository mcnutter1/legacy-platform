<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Cash-value history for permanent life policies, and an optional link to the account that reports the value (e.g. from Monarch). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurance_policies', function (Blueprint $t) {
            $t->wsRef('account_id', 'accounts');
        });

        Schema::create('policy_values', function (Blueprint $t) {
            $t->root();
            $t->wsRef('policy_id', 'insurance_policies', false);
            $t->date('as_of');
            $t->money('cash_value');
            $t->money('surrender_value');
            $t->money('loan_balance');
            $t->money('death_benefit');
            $t->string('notes')->nullable();
            $t->tracking();
            $t->unique(['policy_id', 'as_of']);
        });
    }

    public function down(): void {}
};
