<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Home systems & fixtures: the mechanical systems, appliances and fixtures in a home (furnace, water heater, oven…),
 * with where they came from (the house, an improvement, a replacement), their warranties and their service history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('home_systems', function (Blueprint $t) {
            $t->root();
            $t->wsRef('property_id', 'properties', false);
            $t->string('kind', 40);
            $t->string('category', 24);
            $t->string('name', 160);
            $t->string('location', 120)->nullable();
            $t->string('manufacturer', 120)->nullable();
            $t->string('model', 120)->nullable();
            $t->string('serial_number', 120)->nullable();
            $t->string('capacity', 80)->nullable();
            $t->string('fuel', 16)->nullable();
            $t->string('origin', 24)->nullable();
            $t->date('installed_on')->nullable();
            $t->boolean('install_date_estimated')->default(false);
            $t->wsRef('improvement_id', 'property_improvements');
            $t->wsRef('replaces_id', 'home_systems');
            $t->wsRef('installer_id', 'contacts');
            $t->money('purchase_cost');
            $t->string('quality_tier', 16)->default('standard');
            $t->decimal('expected_life_years', 6, 2)->nullable();
            $t->unsignedSmallInteger('service_interval_months')->nullable();
            $t->string('coverage_class', 24)->nullable();
            $t->money('replacement_cost');
            $t->date('replacement_cost_as_of')->nullable();
            $t->string('replacement_cost_method', 24)->nullable();
            $t->text('replacement_cost_note')->nullable();
            $t->string('condition', 16)->nullable();
            $t->string('status', 16)->default('in_service');
            $t->date('removed_on')->nullable();
            $t->text('notes')->nullable();
            $t->tracking();
            $t->index(['property_id', 'category']);
        });
        Schema::create('home_system_warranties', function (Blueprint $t) {
            $t->root();
            $t->wsRef('system_id', 'home_systems', false);
            $t->string('kind', 24);
            $t->string('coverage', 24)->nullable();
            $t->string('covers', 160)->nullable();
            $t->string('provider', 160);
            $t->wsRef('provider_id', 'contacts');
            $t->date('starts_on');
            $t->date('ends_on')->nullable();
            $t->boolean('registered')->nullable();
            $t->text('registration_number')->nullable();
            $t->string('claim_contact', 160)->nullable();
            $t->money('cost');
            $t->boolean('transferable')->nullable();
            $t->wsRef('document_id', 'documents');
            $t->text('notes')->nullable();
            $t->tracking();
            $t->index(['system_id', 'ends_on']);
        });
        Schema::create('home_system_services', function (Blueprint $t) {
            $t->root();
            $t->wsRef('system_id', 'home_systems', false);
            $t->date('service_on');
            $t->string('kind', 24);
            $t->string('summary', 200);
            $t->string('parts', 200)->nullable();
            $t->wsRef('provider_id', 'contacts');
            $t->money('cost');
            $t->string('paid_by', 24)->nullable();
            $t->money('out_of_pocket');
            $t->wsRef('warranty_id', 'home_system_warranties');
            $t->date('next_due_on')->nullable();
            $t->wsRef('document_id', 'documents');
            $t->wsRef('expense_id', 'property_expenses');
            $t->text('notes')->nullable();
            $t->tracking();
            $t->index(['system_id', 'service_on']);
        });
    }

    public function down(): void {}
};
