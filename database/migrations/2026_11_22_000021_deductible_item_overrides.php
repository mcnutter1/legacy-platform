<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deductible_items', function (Blueprint $t) {
            $t->money('amount_override')->nullable()->after('amount');
        });
    }

    public function down(): void {}
};
