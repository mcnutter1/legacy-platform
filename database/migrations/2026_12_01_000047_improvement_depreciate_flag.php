<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A rental's improvements can be left out of depreciation one by one. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_improvements', function (Blueprint $t) {
            $t->boolean('depreciate')->default(true);
        });
    }

    public function down(): void {}
};
