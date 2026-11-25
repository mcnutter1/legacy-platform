<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Non-cash charitable donations valued item by item, and per-property rental tax elections. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('charitable_donations', function (Blueprint $t) {
            $t->root();
            $t->unsignedSmallInteger('tax_year');
            $t->date('donated_on');
            $t->string('charity_name', 160);
            $t->string('charity_address')->nullable();
            $t->string('kind', 24)->default('goods');
            $t->json('items')->nullable();
            $t->money('total_value');
            $t->boolean('acknowledgment')->default(false);
            $t->string('how_acquired', 24)->nullable();
            $t->string('acquired_on', 24)->nullable();
            $t->money('cost_basis');
            $t->boolean('appraisal')->default(false);
            $t->wsRef('receipt_document_id', 'documents');
            $t->text('notes')->nullable();
            $t->tracking();
            $t->index(['workspace_id', 'tax_year']);
        });

        Schema::table('properties', function (Blueprint $t) {
            $t->string('rental_allocation_method', 8)->nullable();
            $t->boolean('active_participation')->nullable();
            $t->boolean('material_participation')->nullable();
        });
    }

    public function down(): void {}
};
