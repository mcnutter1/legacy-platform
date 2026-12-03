<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vehicle and boat specifics: trim, drivetrain, engine, options… (`specs`, keys per kind in Taxonomy::ASSET_SPECS) and
 * the trims and options available for the make/model/year (`specs_catalog`, from the AI catalog). Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $t) {
            $t->json('specs')->nullable();
            $t->json('specs_catalog')->nullable();
            $t->timestamp('specs_catalog_at')->nullable();
        });
    }

    public function down(): void {}
};
