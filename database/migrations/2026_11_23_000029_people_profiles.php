<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('person_documents', function (Blueprint $t) {
            $t->root();
            $t->wsRef('person_id', 'persons', false);
            $t->string('kind', 32);
            $t->string('label')->nullable();
            $t->text('number_last4')->nullable();
            $t->string('issuing_authority')->nullable();
            $t->date('issued_on')->nullable();
            $t->date('expires_on')->nullable();
            $t->unsignedSmallInteger('renew_reminder_days')->nullable();
            $t->string('status', 16)->default('current');
            $t->string('original_location')->nullable();
            $t->wsRef('document_id', 'documents');
            $t->text('notes')->nullable();
            $t->tracking();
        });

        Schema::create('person_medical', function (Blueprint $t) {
            $t->root();
            $t->wsRef('person_id', 'persons', false);
            $t->string('blood_type', 8)->nullable();
            $t->text('allergies')->nullable();
            $t->text('medications')->nullable();
            $t->text('conditions')->nullable();
            $t->wsRef('primary_physician_contact_id', 'contacts');
            $t->wsRef('dentist_contact_id', 'contacts');
            $t->string('preferred_hospital')->nullable();
            $t->boolean('organ_donor')->nullable();
            $t->text('emergency_notes')->nullable();
            $t->tracking();
        });

        Schema::create('education_records', function (Blueprint $t) {
            $t->root();
            $t->wsRef('person_id', 'persons', false);
            $t->string('institution');
            $t->string('level', 24);
            $t->string('program')->nullable();
            $t->date('start_on')->nullable();
            $t->date('end_on')->nullable();
            $t->unsignedSmallInteger('graduation_year')->nullable();
            $t->string('status', 16)->default('enrolled');
            $t->money('annual_cost');
            $t->text('notes')->nullable();
            $t->tracking();
        });

        Schema::create('college_plans', function (Blueprint $t) {
            $t->root();
            $t->wsRef('person_id', 'persons', false);
            $t->unsignedSmallInteger('start_year');
            $t->unsignedTinyInteger('years')->default(4);
            $t->string('school_type', 24)->default('in_state_public');
            $t->money('annual_cost');
            $t->decimal('cost_inflation', 8, 4)->nullable();
            $t->money('expected_aid');
            $t->decimal('return_rate', 8, 4)->nullable();
            $t->money('monthly_contribution');
            $t->decimal('coverage_goal', 8, 4)->nullable();
            $t->text('notes')->nullable();
            $t->tracking();
        });

        Schema::create('document_links', function (Blueprint $t) {
            $t->root();
            $t->wsRef('document_id', 'documents', false);
            $t->string('subject_type', 16);
            $t->ulid('subject_id');
            $t->string('role', 32)->nullable();
            $t->tracking();
            $t->index(['subject_type', 'subject_id']);
        });

        Schema::table('accounts', function (Blueprint $t) {
            $t->wsRef('beneficiary_person_id', 'persons');
        });
    }

    public function down(): void {}
};
