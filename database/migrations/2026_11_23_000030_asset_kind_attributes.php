<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Kind-specific asset attributes (plates, hull/tail numbers, odometer, materials, condition…). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $t) {
            $t->string('license_plate', 16)->nullable();
            $t->string('registration_number', 32)->nullable();
            $t->string('color', 32)->nullable();
            $t->unsignedInteger('odometer')->nullable();
            $t->date('odometer_as_of')->nullable();
            $t->unsignedInteger('engine_hours')->nullable();
            $t->decimal('length_ft', 10, 4)->nullable();
            $t->string('materials')->nullable();
            $t->string('dimensions', 128)->nullable();
            $t->string('condition', 32)->nullable();
            $t->unsignedInteger('quantity')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('assets', function (Blueprint $t) {
            $t->dropColumn(['license_plate', 'registration_number', 'color', 'odometer', 'odometer_as_of', 'engine_hours', 'length_ft', 'materials', 'dimensions', 'condition', 'quantity']);
        });
    }
};
