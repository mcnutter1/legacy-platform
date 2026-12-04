<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Report packages also keep their PDF as its own vault document, so it opens without unzipping. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('report_manifests', function (Blueprint $t) {
            $t->ulid('pdf_document_id')->nullable();
        });
    }

    public function down(): void {}
};
