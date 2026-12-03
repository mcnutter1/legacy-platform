<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Snapshots record the size of the vault files held offsite, not just the database export. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_runs', function (Blueprint $t) {
            $t->unsignedBigInteger('vault_bytes')->nullable();
        });
    }

    public function down(): void {}
};
