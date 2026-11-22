<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $t) {
            $t->string('tax_portal_url', 500)->nullable();
            $t->ulid('tax_portal_membership_id')->nullable();
            $t->timestamp('tax_portal_synced_at')->nullable();
            $t->string('tax_portal_status', 16)->nullable();
            $t->string('tax_portal_error')->nullable();
        });
    }

    public function down(): void {}
};
