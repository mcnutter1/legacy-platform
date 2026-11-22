<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('policy_coverages', function (Blueprint $t) {
            $t->string('line_kind', 16)->default('coverage');
            $t->string('limit_text', 64)->nullable();
            $t->money('premium');
        });

        Schema::table('insurance_policies', function (Blueprint $t) {
            $t->date('extended_term_end')->nullable();
            $t->boolean('employer_sponsored')->default(false);
            $t->text('notes')->nullable();
        });

        Schema::create('policy_premiums', function (Blueprint $t) {
            $t->root();
            $t->wsRef('policy_id', 'insurance_policies', false);
            $t->unsignedSmallInteger('period_year');
            $t->money('amount');
            $t->string('notes')->nullable();
            $t->tracking();
            $t->unique(['policy_id', 'period_year']);
        });
    }

    public function down(): void {}
};
