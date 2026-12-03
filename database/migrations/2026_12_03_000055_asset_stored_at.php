<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Assets: where a physical item is kept (one of the family's properties). Personal property stored at a home counts
 * toward that home's contents (Coverage C) estimate; vehicles and boats record it for reference only. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $t) {
            $t->wsRef('stored_at_property_id', 'properties');
            $t->index(['workspace_id', 'stored_at_property_id']);
        });
    }

    public function down(): void {}
};
