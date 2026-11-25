<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Terms of a cash-value life policy that drive its cash value projection and surrender scenarios. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurance_policies', function (Blueprint $t) {
            $t->decimal('credited_rate', 12, 8)->nullable();
            $t->decimal('guaranteed_rate', 12, 8)->nullable();
            $t->decimal('premium_load_pct', 12, 8)->nullable();
            $t->money('monthly_policy_fee');
            $t->money('monthly_coi');
            $t->decimal('coi_growth', 12, 8)->nullable();
            $t->date('surrender_charge_ends')->nullable();
            $t->json('rop_anniversaries')->nullable();
            $t->unsignedSmallInteger('lapse_protection_to_age')->nullable();
        });
    }

    public function down(): void {}
};
