<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Emailed imports: per-member addresses, received messages and their attachments (held in the vault until filed). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbound_addresses', function (Blueprint $t) {
            $t->root();
            $t->wsRef('membership_id', 'memberships', false);
            $t->string('local_part', 64)->unique();
            $t->json('allowed_senders')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamp('last_received_at')->nullable();
            $t->tracking();
        });

        Schema::create('inbound_messages', function (Blueprint $t) {
            $t->root();
            $t->wsRef('address_id', 'inbound_addresses', false);
            $t->wsRef('membership_id', 'memberships', false);
            $t->string('ses_message_id', 128);
            $t->string('s3_key', 255);
            $t->string('message_id_header', 255)->nullable();
            $t->string('from_address', 255)->nullable();
            $t->string('from_name', 255)->nullable();
            $t->text('subject')->nullable();
            $t->longText('body_text')->nullable();
            $t->json('recipients')->nullable();
            $t->json('verdicts')->nullable();
            $t->boolean('trusted')->default(false);
            $t->string('status', 16)->default('processing'); // processing|new|held|filed|dismissed|failed
            $t->string('error', 500)->nullable();
            $t->unsignedInteger('size_bytes')->nullable();
            $t->unsignedSmallInteger('attachment_count')->default(0);
            $t->timestamp('received_at')->nullable();
            $t->tracking();
            $t->unique(['ses_message_id', 'address_id']);
            $t->index(['workspace_id', 'status', 'received_at']);
        });

        Schema::create('inbound_attachments', function (Blueprint $t) {
            $t->root();
            $t->wsRef('message_id', 'inbound_messages', false);
            $t->wsRef('document_id', 'documents');
            $t->string('filename', 255);
            $t->string('mime', 128)->nullable();
            $t->unsignedInteger('size_bytes')->default(0);
            $t->char('sha256', 64)->nullable();
            $t->string('status', 16); // pending|filed|discarded|unsupported|too_large
            $t->string('note', 300)->nullable();
            $t->timestamps();
        });

        Schema::table('documents', function (Blueprint $t) {
            $t->boolean('inbox_pending')->default(false);
        });
    }

    public function down(): void {}
};
