<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Institution rules: rename or re-brand what a data source calls an institution (e.g. a mortgage servicer that changed
 * hands) and say which website its logo comes from. Applied when sync creates accounts, to existing accounts when a
 * rule is saved, and by the logo lookup. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('institution_rules', function (Blueprint $t) {
            $t->root(false);
            $t->string('match_text', 120);
            $t->string('match_field', 16)->default('either');
            $t->string('provider', 32)->nullable();
            $t->string('set_institution', 160)->nullable();
            $t->string('logo_domain', 120)->nullable();
            $t->string('rename_to', 255)->nullable();
            $t->integer('position')->default(100);
            $t->boolean('active')->default(true);
            $t->text('notes')->nullable();
            $t->tracking();
            $t->index(['workspace_id', 'active', 'position']);
        });
    }

    public function down(): void {}
};
