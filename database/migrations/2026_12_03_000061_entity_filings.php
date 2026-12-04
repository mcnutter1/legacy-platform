<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business filings: the facts the filing rules need on an entity (state entity id, NAICS, principal address, whether it
 * has employees, pays contractors or collects sales tax, states it is registered in) and, on each obligation, the rule
 * and period it was generated for, the form and authority, fees, and how it was filed. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('legal_entities', function (Blueprint $t) {
            $t->string('state_entity_id', 40)->nullable();
            $t->string('naics_code', 10)->nullable();
            $t->text('principal_address')->nullable();
            $t->boolean('has_employees')->nullable();
            $t->boolean('pays_contractors')->nullable();
            $t->boolean('collects_sales_tax')->nullable();
            $t->string('sales_tax_frequency', 16)->nullable();
            $t->json('foreign_states')->nullable();
            $t->boolean('auto_filings')->default(true);
        });
        Schema::table('legal_obligations', function (Blueprint $t) {
            $t->string('rule_key', 48)->nullable();
            $t->string('period', 16)->nullable();
            $t->date('period_start')->nullable();
            $t->date('period_end')->nullable();
            $t->string('form', 80)->nullable();
            $t->string('authority', 80)->nullable();
            $t->money('fee');
            $t->string('portal_url', 255)->nullable();
            $t->date('filed_on')->nullable();
            $t->text('confirmation')->nullable();
            $t->money('amount_paid');
            $t->wsRef('document_id', 'documents');
            $t->boolean('generated')->default(false);
            $t->index(['entity_id', 'rule_key', 'period']);
        });
    }

    public function down(): void {}
};
