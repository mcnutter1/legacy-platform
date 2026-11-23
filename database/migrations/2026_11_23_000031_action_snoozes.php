<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Per-member snoozes for generated action items (renewals, expirations, payments, missing info). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('action_snoozes', function (Blueprint $t) {
            $t->root(false);
            $t->ulid('membership_id');
            $t->string('item_key', 80);
            $t->date('snoozed_until');
            $t->string('note', 255)->nullable();
            $t->timestamps();
            $t->unique(['workspace_id', 'membership_id', 'item_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('action_snoozes');
    }
};
