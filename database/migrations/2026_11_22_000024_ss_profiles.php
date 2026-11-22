<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ss_profiles', function (Blueprint $t) {
            $t->root();
            $t->wsRef('person_id', 'persons', false);
            $t->json('earnings')->nullable();
            $t->date('statement_date')->nullable();
            $t->money('statement_pia')->nullable();
            $t->money('future_earnings')->nullable();
            $t->string('source', 16)->default('manual');
            $t->text('notes')->nullable();
            $t->tracking();
        });
    }

    public function down(): void {}
};
