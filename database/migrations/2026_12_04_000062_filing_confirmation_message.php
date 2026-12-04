<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A filing remembers the emailed confirmation that closed it, so a message is matched to one filing at most. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('legal_obligations', function (Blueprint $t) {
            $t->ulid('confirmation_message_id')->nullable();
        });
    }

    public function down(): void {}
};
