<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The bank payment (Monarch) that settled a property tax installment, alongside what the municipal portal says. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_tax_installments', function (Blueprint $t) {
            $t->date('bank_paid_on')->nullable();
            $t->money('bank_amount');
            $t->string('bank_payee', 120)->nullable();
            $t->string('bank_ref', 191)->nullable();
        });
    }

    public function down(): void {}
};
