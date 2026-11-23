<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forecast_scenarios', function (Blueprint $t) {
            $t->root();
            $t->string('name');
            $t->boolean('is_primary')->default(false);
            $t->json('config');
            $t->text('notes')->nullable();
            $t->tracking();
        });
    }

    public function down(): void {}
};
