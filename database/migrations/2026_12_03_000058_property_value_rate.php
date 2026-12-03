<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A home's expected yearly change in value, set by the owner (default: the forecast's real-estate rate). Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $t) {
            $t->decimal('value_rate', 8, 5)->nullable();
            $t->string('value_rate_source', 16)->nullable();
            $t->string('value_rate_note', 500)->nullable();
        });
    }

    public function down(): void {}
};
