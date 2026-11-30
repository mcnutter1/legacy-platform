<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Improvements are grouped into projects and credited to a contractor or vendor (a contact). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_improvements', function (Blueprint $t) {
            $t->string('project', 120)->nullable();
            $t->wsRef('contractor_id', 'contacts');
        });
    }

    public function down(): void {}
};
