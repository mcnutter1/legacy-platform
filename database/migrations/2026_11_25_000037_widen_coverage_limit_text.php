<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Coverage descriptions (riders, conversion and renewal terms) need more than 64 characters; the API already allows 255. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('policy_coverages', function (Blueprint $t) {
            $t->string('limit_text', 255)->nullable()->change();
        });
    }

    public function down(): void {}
};
