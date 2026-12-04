<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Insurance claims in detail: the stage a claim is in (with a timeline of stage changes), the contractor quotes,
 * a line-by-line breakdown of what was claimed, approved, depreciated or denied, and the payments received.
 * Additive only; the existing `status` stays and follows the stage.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurance_claims', function (Blueprint $t) {
            $t->text('claim_number')->nullable();
            $t->string('stage', 24)->default('reported');
            $t->string('cause', 24)->nullable();
            $t->wsRef('property_id', 'properties');
            $t->wsRef('asset_id', 'assets');
            $t->date('reported_on')->nullable();
            $t->money('deductible');
            $t->string('deductible_basis', 24)->nullable();
            $t->string('adjuster', 160)->nullable();
            $t->text('adjuster_contact')->nullable();
            $t->string('public_adjuster', 160)->nullable();
            $t->wsRef('public_adjuster_id', 'contacts');
            $t->decimal('public_adjuster_fee_pct', 5, 2)->nullable();
            $t->date('closed_on')->nullable();
            $t->text('notes')->nullable();
            $t->index(['workspace_id', 'property_id']);
        });
        Schema::create('claim_events', function (Blueprint $t) {
            $t->root();
            $t->wsRef('claim_id', 'insurance_claims', false);
            $t->string('stage', 24);
            $t->date('occurred_on');
            $t->string('title', 200);
            $t->text('notes')->nullable();
            $t->tracking();
            $t->index(['claim_id', 'occurred_on']);
        });
        Schema::create('claim_quotes', function (Blueprint $t) {
            $t->root();
            $t->wsRef('claim_id', 'insurance_claims', false);
            $t->string('contractor', 160);
            $t->wsRef('contractor_id', 'contacts');
            $t->string('trade', 24)->nullable();
            $t->date('quoted_on')->nullable();
            $t->money('subtotal');
            $t->money('tax');
            $t->money('total');
            $t->string('status', 16)->default('received');
            $t->text('scope')->nullable();
            $t->text('exclusions')->nullable();
            $t->wsRef('document_id', 'documents');
            $t->text('notes')->nullable();
            $t->tracking();
            $t->index(['claim_id', 'status']);
        });
        Schema::create('claim_items', function (Blueprint $t) {
            $t->root();
            $t->wsRef('claim_id', 'insurance_claims', false);
            $t->wsRef('quote_id', 'claim_quotes');
            $t->wsRef('coverage_id', 'policy_coverages');
            $t->string('category', 24);
            $t->string('description', 200);
            $t->money('claimed_amount');
            $t->money('approved_amount');
            $t->money('depreciation');
            $t->string('decision', 16)->default('pending');
            $t->text('reason')->nullable();
            $t->tracking();
            $t->index(['claim_id', 'decision']);
        });
        Schema::create('claim_payments', function (Blueprint $t) {
            $t->root();
            $t->wsRef('claim_id', 'insurance_claims', false);
            $t->date('paid_on');
            $t->string('kind', 24);
            $t->money('amount');
            $t->string('payer', 160)->nullable();
            $t->string('payee', 160)->nullable();
            $t->text('reference')->nullable();
            $t->wsRef('document_id', 'documents');
            $t->text('notes')->nullable();
            $t->tracking();
            $t->index(['claim_id', 'paid_on']);
        });
    }

    public function down(): void {}
};
