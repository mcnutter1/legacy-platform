<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deductible_items', function (Blueprint $t) {
            $t->root();
            $t->unsignedSmallInteger('tax_year');
            $t->string('bucket', 24);
            $t->string('bucket_source', 8)->default('map'); // map|manual
            $t->string('status', 16)->default('included'); // included|excluded
            $t->date('posted_on');
            $t->money('amount');
            $t->string('merchant')->nullable();
            $t->string('description')->nullable();
            $t->string('source_category', 96)->nullable();
            $t->wsRef('account_id', 'accounts');
            $t->ulid('connection_id')->nullable();
            $t->string('external_id', 191);
            $t->text('notes')->nullable();
            $t->tracking();
            $t->unique(['workspace_id', 'external_id']);
            $t->index(['workspace_id', 'tax_year', 'bucket']);
        });
    }

    public function down(): void {}
};
