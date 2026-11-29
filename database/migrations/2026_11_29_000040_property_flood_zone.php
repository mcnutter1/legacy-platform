<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** FEMA flood zone and flood risk per property; the insurance coverage matrix uses them to judge whether flood cover is needed. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $t) {
            $t->string('flood_zone', 16)->nullable();
            $t->string('flood_risk', 16)->nullable();
        });
    }

    public function down(): void {}
};
