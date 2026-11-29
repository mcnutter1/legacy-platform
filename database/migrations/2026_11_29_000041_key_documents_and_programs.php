<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Key documents on assets and properties (registration, title, deed, permits…), kind-specific details and renewal history
 * on every key document, and loyalty / membership programs on people.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('person_documents', function (Blueprint $t) {
            $t->json('details')->nullable();
            $t->json('history')->nullable();
        });
        foreach (['asset_documents' => ['asset_id', 'assets'], 'property_documents' => ['property_id', 'properties']] as $table => [$parent, $ref]) {
            Schema::create($table, function (Blueprint $t) use ($parent, $ref) {
                $t->root();
                $t->wsRef($parent, $ref, false);
                $t->string('kind', 40);
                $t->string('label')->nullable();
                $t->text('number')->nullable();
                $t->string('issuing_authority')->nullable();
                $t->date('issued_on')->nullable();
                $t->date('expires_on')->nullable();
                $t->unsignedSmallInteger('renew_reminder_days')->nullable();
                $t->string('status', 16)->default('current');
                $t->string('original_location')->nullable();
                $t->wsRef('document_id', 'documents');
                $t->json('details')->nullable();
                $t->json('history')->nullable();
                $t->text('notes')->nullable();
                $t->tracking();
                $t->index([$parent, 'kind']);
            });
        }
        Schema::create('person_programs', function (Blueprint $t) {
            $t->root();
            $t->wsRef('person_id', 'persons', false);
            $t->string('kind', 24);
            $t->string('program');
            $t->text('member_number')->nullable();
            $t->string('status_level')->nullable();
            $t->date('status_expires_on')->nullable();
            $t->bigInteger('balance')->nullable();
            $t->date('balance_as_of')->nullable();
            $t->date('points_expire_on')->nullable();
            $t->wsRef('document_id', 'documents');
            $t->text('notes')->nullable();
            $t->tracking();
        });
    }

    public function down(): void {}
};
