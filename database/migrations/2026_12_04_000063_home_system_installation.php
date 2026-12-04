<?php

use App\Resources\Taxonomy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Appliances that come both ways (a refrigerator can be built in or freestanding) record how they're installed; that
 * decides whether they're part of the dwelling (Coverage A) or personal property (Coverage C). Existing rows take the
 * installation that matches the coverage class they already have, so nothing changes class. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('home_systems', function (Blueprint $t) {
            $t->string('installation', 16)->nullable();
        });
        DB::table('home_systems')->whereIn('kind', Taxonomy::HOME_SYSTEM_INSTALLABLE)->where('coverage_class', 'dwelling')->update(['installation' => 'built_in']);
        DB::table('home_systems')->whereIn('kind', Taxonomy::HOME_SYSTEM_INSTALLABLE)->where('coverage_class', 'personal_property')->update(['installation' => 'freestanding']);
    }

    public function down(): void {}
};
