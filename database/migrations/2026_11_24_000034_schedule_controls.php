<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('source_connections', function (Blueprint $t) {
            $t->string('sync_at', 5)->nullable();
            $t->boolean('schedule_paused')->default(false);
        });
        Schema::table('properties', function (Blueprint $t) {
            $t->unsignedSmallInteger('tax_portal_interval_hours')->default(24);
            $t->string('tax_portal_at', 5)->nullable()->default('06:00');
            $t->boolean('tax_portal_paused')->default(false);
            $t->timestamp('tax_portal_next_at')->nullable();
        });
    }

    public function down(): void {}
};
