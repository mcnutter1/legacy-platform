<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Asset valuation engine: each asset's expected yearly change in value (from the AI estimate, the owner, or the
 * per-kind baseline when empty) and when it was last valued automatically. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $t) {
            $t->decimal('value_rate', 8, 5)->nullable();
            $t->string('value_rate_source', 16)->nullable();
            $t->string('value_rate_note', 500)->nullable();
            $t->timestamp('auto_valued_at')->nullable();
            $t->string('auto_value_error', 300)->nullable();
        });
    }

    public function down(): void {}
};
