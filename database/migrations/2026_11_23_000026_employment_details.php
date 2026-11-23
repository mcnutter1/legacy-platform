<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employment_roles', function (Blueprint $t) {
            $t->root();
            $t->wsRef('employment_id', 'employments', false);
            $t->string('title');
            $t->string('level', 64)->nullable();
            $t->string('department')->nullable();
            $t->date('effective_on');
            $t->date('end_on')->nullable();
            $t->money('base_salary');
            $t->decimal('bonus_target_pct', 8, 4)->nullable();
            $t->string('change_reason', 16)->nullable();
            $t->text('notes')->nullable();
            $t->tracking();
        });

        Schema::create('employment_benefits', function (Blueprint $t) {
            $t->root();
            $t->wsRef('employment_id', 'employments', false);
            $t->string('kind', 24);
            $t->string('name');
            $t->string('provider')->nullable();
            $t->string('coverage_level', 24)->nullable();
            $t->money('employee_cost');
            $t->money('employer_cost');
            $t->string('cost_frequency', 16)->default('per_paycheck');
            $t->money('amount');
            $t->string('amount_text', 64)->nullable();
            $t->date('start_on')->nullable();
            $t->date('end_on')->nullable();
            $t->text('notes')->nullable();
            $t->tracking();
        });

        Schema::table('insurance_policies', function (Blueprint $t) {
            $t->wsRef('employment_id', 'employments');
        });

        Schema::table('tax_documents', function (Blueprint $t) {
            $t->wsRef('employment_id', 'employments');
        });
    }

    public function down(): void {}
};
