<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Day of month a loan is usually paid and the payee as it appears on bank transactions, learned from synced payments. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('liabilities', function (Blueprint $t) {
            $t->unsignedTinyInteger('payment_day')->nullable();
            $t->string('payee', 120)->nullable();
        });
        Schema::table('liability_payments', function (Blueprint $t) {
            $t->index(['liability_id', 'source_ref']);
        });
    }

    public function down(): void {}
};
