<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('liabilities', function (Blueprint $t) {
            $t->money('interest_ytd');
            $t->date('interest_ytd_as_of')->nullable();
        });
    }

    public function down(): void {}
};
