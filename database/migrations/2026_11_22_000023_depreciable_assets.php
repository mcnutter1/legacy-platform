<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_improvements', function (Blueprint $t) {
            $t->decimal('bonus_pct', 8, 6)->nullable();
            $t->money('section_179');
            $t->money('prior_depreciation');
            $t->money('annual_amount');
            $t->date('disposed_on')->nullable();
            $t->text('notes')->nullable();
        });
    }

    public function down(): void {}
};
