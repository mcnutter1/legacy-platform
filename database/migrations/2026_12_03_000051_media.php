<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Logos and photos for records: public images (brand logos, street-level photos of homes, reference photos of
 * vehicles/boats) and the owner's own uploads, re-encoded and stored once per workspace, with source and license.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media', function (Blueprint $t) {
            $t->root(false);
            $t->char('sha256', 64);
            $t->string('mime', 32);
            $t->unsignedSmallInteger('width');
            $t->unsignedSmallInteger('height');
            $t->unsignedInteger('bytes');
            $t->string('storage_path', 255);
            $t->string('source', 24);
            $t->text('source_url')->nullable();
            $t->text('page_url')->nullable();
            $t->string('license', 120)->nullable();
            $t->string('attribution', 300)->nullable();
            $t->timestamps();
            $t->unique(['workspace_id', 'sha256']);
        });

        // Unscoped: access follows the linked record (instruments are workspace-wide), checked on every read.
        Schema::create('record_media', function (Blueprint $t) {
            $t->root(false);
            $t->string('subject_type', 40);
            $t->ulid('subject_id');
            $t->string('role', 16);
            $t->ulid('media_id')->nullable();
            $t->foreign('media_id')->references('id')->on('media')->nullOnDelete();
            // auto: found by search (replaced when searched again); pinned: chosen by a person; none: no image wanted.
            $t->string('status', 12)->default('auto');
            $t->string('query', 255)->nullable();
            $t->string('domain', 255)->nullable();
            $t->json('candidates')->nullable();
            $t->string('fingerprint', 64)->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->string('error', 300)->nullable();
            $t->timestamps();
            $t->unique(['workspace_id', 'subject_type', 'subject_id', 'role'], 'record_media_subject_unique');
        });

        // Keys for optional image providers (Logo.dev, Google Street View), entered in Integrations.
        Schema::create('media_providers', function (Blueprint $t) {
            $t->root(false);
            $t->string('provider', 24);
            $t->boolean('enabled')->default(true);
            $t->text('credential_encrypted')->nullable();
            $t->string('credential_hint', 40)->nullable();
            $t->json('config')->nullable();
            $t->unsignedInteger('edit_version')->default(1);
            $t->timestamps();
            $t->unique(['workspace_id', 'provider']);
        });
    }

    public function down(): void {}
};
