<?php

namespace App\Services\Integrations\Providers;

/** AwardWallet Business Account Access API: loyalty balances, elite status and vouchers of connected people (read-only). */
final class AwardWalletProvider extends Provider
{
    public function key(): string
    {
        return 'awardwallet';
    }

    public function label(): string
    {
        return 'AwardWallet';
    }

    public function authKind(): string
    {
        return 'api_key';
    }

    public function transport(): string
    {
        return 'rest';
    }

    public function target(): ?string
    {
        return 'household';
    }

    public function defaultUrl(): string
    {
        return 'https://business.awardwallet.com/api/export/v2';
    }

    public function allowedHosts(): array
    {
        return ['business.awardwallet.com'];
    }

    public function keyHeader(): string
    {
        return 'X-Authentication';
    }

    public function featureFlag(): string
    {
        return 'connector_awardwallet_api';
    }

    public function instructions(): array
    {
        return [
            'summary' => 'Loyalty programs from AwardWallet: balances, elite status and progress, expiring points, recent activity, plus gift cards, vouchers and certificates. Each AwardWallet user or member is matched to a person here; programs land on that person.',
            'steps' => [
                'Sign in to your personal AwardWallet account (the administrator needs AwardWallet Plus), open the menu and choose "Create a business account". The Business account is free.',
                'From the Business account, connect your personal account to it (Members → Connect, or accept the invitation from your personal account) with "Full control" or "Read-only" access to your loyalty accounts. Repeat for each family member who has their own AwardWallet login; people you track inside your account can be added as Members.',
                'In the Business account (business.awardwallet.com) open the account settings, find the API section and copy your API key.',
                'Here, paste the key and click Save key, then Test.',
                'Run a preview: it lists each AwardWallet user and member with the person it matched (by name or email). Pick the person for any that did not match, then Approve & enable sync. Programs sync daily; use Sync now any time.',
            ],
            'links' => [['label' => 'AwardWallet Business', 'url' => 'https://business.awardwallet.com/'], ['label' => 'API documentation', 'url' => 'https://awardwallet.com/api/account']],
            'notes' => [
                'Read-only. Logins, passwords, PINs and sign-in links are never stored; vouchers keep only the last 4 of a card or certificate number.',
                'Estimated values use published point valuations (The Points Guy, monthly) unless you set your own value per point on a program. Programs are not counted in net worth.',
                'Users or members that match no one here are skipped and raised as a decision to review until you map them.',
                'History and points expiration dates come through only for AwardWallet Plus users (or a paid Business subscription); elite status always does. AwardWallet allows 20 detail requests per user or account per 10 minutes, so avoid syncing repeatedly.',
            ],
        ];
    }

    protected function toolPatterns(): array
    {
        return [];
    }
}
