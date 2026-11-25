<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('equity_exit_models', function (Blueprint $t) {
            $t->money('ebitda');
            $t->decimal('ebitda_multiple', 12, 4)->nullable();
        });
    }

    public function down(): void {}
};
