<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Encrypted JPEG preview per document version (same data key as the file). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_versions', function (Blueprint $t) {
            $t->string('thumb_path')->nullable();
            $t->char('thumb_sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('document_versions', function (Blueprint $t) {
            $t->dropColumn(['thumb_path', 'thumb_sha256']);
        });
    }
};
