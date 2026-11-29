<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Offsite snapshot history: each hourly backup, its daily verification and weekly restore drill. System-wide, not workspace data. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_runs', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->string('snapshot_id', 40)->unique();
            $t->string('kind', 16);
            $t->string('status', 16);
            $t->string('store', 255)->nullable();
            $t->string('release', 64)->nullable();
            $t->unsignedInteger('tables')->default(0);
            $t->unsignedBigInteger('rows')->default(0);
            $t->unsignedBigInteger('bytes')->default(0);
            $t->unsignedInteger('vault_new')->default(0);
            $t->unsignedInteger('vault_total')->default(0);
            $t->text('error')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->string('verify_status', 16)->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->json('verify_detail')->nullable();
            $t->string('drill_status', 16)->nullable();
            $t->timestamp('drilled_at')->nullable();
            $t->json('drill_detail')->nullable();
            $t->timestamps();
            $t->index(['status', 'started_at']);
        });
    }

    public function down(): void {}
};
