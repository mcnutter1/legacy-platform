<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Studio-shot photos record their plain backdrop colour so any frame can letterbox them uniformly. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $t) {
            $t->string('backdrop', 7)->nullable();
        });
    }

    public function down(): void
    {
        // Expand-only: the column is left in place.
    }
};
