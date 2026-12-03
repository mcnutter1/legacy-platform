<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Richer loyalty programs (currency, point value, tiers, progress, expiring points, sub-accounts, recent activity) and
 * provenance for programs synced from AwardWallet. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('person_programs', function (Blueprint $t) {
            $t->string('currency', 16)->nullable();
            $t->decimal('point_value_cents', 20, 8)->nullable();
            $t->money('estimated_value');
            $t->money('face_value');
            $t->text('card_last4')->nullable();
            $t->integer('status_rank')->nullable();
            $t->string('next_level')->nullable();
            $t->bigInteger('status_points')->nullable();
            $t->bigInteger('points_to_next_level')->nullable();
            $t->bigInteger('lifetime_points')->nullable();
            $t->bigInteger('ytd_points')->nullable();
            $t->bigInteger('expiring_balance')->nullable();
            $t->date('member_since')->nullable();
            $t->date('last_activity_on')->nullable();
            $t->string('alliance', 32)->nullable();
            $t->json('sub_accounts')->nullable();
            // Sealed (Registry::CONFIDENTIAL), so text rather than json.
            $t->longText('history')->nullable();
            $t->string('provider_code', 64)->nullable();
            $t->string('external_id', 64)->nullable();
            $t->string('source', 32)->nullable();
            $t->ulid('source_ref')->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->string('sync_error')->nullable();
            $t->index(['workspace_id', 'source_ref', 'external_id']);
        });
    }

    public function down(): void {}
};
