<?php

namespace App\Services\Integrations;

use App\Support\AccessContext;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Institution rules: data sources name institutions their own way ("E*TRADE from Morgan Stanley", "Apple Card, Cash,
 * and Savings") or keep an old name after a loan is sold ("United Wholesale Mortgage" now serviced by Carrington).
 * A workspace rule (first match by position) can set the institution, rename the account and pick the logo's website;
 * built-in rules only supply the logo website for well-known long names and never change data.
 *
 * Rules apply when sync creates an account, to existing matching accounts when a rule is saved, and in the logo lookup.
 * Sync never rewrites names afterwards, so edits made by hand are kept.
 */
final class InstitutionRules
{
    /** pattern => logo website. Matched against the institution, or the account name when there is none. */
    public const BUILT_IN = [
        '/\be\s?\*?\s?trade\b/i' => 'etrade.com',
        '/^apple (card|cash|savings)\b/i' => 'apple.com',
        '/\bthird federal\b/i' => 'thirdfederal.com',
        '/\b(charles )?schwabb?\b/i' => 'schwab.com',
        '/\bmorgan stanley\b/i' => 'morganstanley.com',
        '/\bcarrington mortgage\b/i' => 'carringtonmortgage.com',
    ];

    /** @return list<object> active rules in order */
    public static function rules(string $workspaceId): array
    {
        return DB::table('institution_rules')->where('workspace_id', $workspaceId)->whereNull('archived_at')->where('active', true)
            ->orderBy('position')->orderBy('created_at')->get()->all();
    }

    public static function matches(object $rule, ?string $provider, ?string $institution, ?string $name): bool
    {
        if ($rule->provider && $rule->provider !== $provider) {
            return false;
        }
        $needle = mb_strtolower(trim((string) $rule->match_text));
        if ($needle === '') {
            return false;
        }
        $in = fn (?string $hay) => $hay !== null && $hay !== '' && str_contains(mb_strtolower($hay), $needle);

        return match ($rule->match_field) {
            'institution' => $in($institution),
            'name' => $in($name),
            default => $in($institution) || $in($name),
        };
    }

    /** The first workspace rule matching this account, if any. */
    public static function match(string $workspaceId, ?string $provider, ?string $institution, ?string $name): ?object
    {
        return self::first(self::rules($workspaceId), $provider, $institution, $name);
    }

    /** @param list<object> $rules */
    public static function first(array $rules, ?string $provider, ?string $institution, ?string $name): ?object
    {
        foreach ($rules as $r) {
            if (self::matches($r, $provider, $institution, $name)) {
                return $r;
            }
        }

        return null;
    }

    /** Logo website for an institution name from the built-in list. */
    public static function builtInDomain(?string $text): ?string
    {
        foreach (self::BUILT_IN as $re => $domain) {
            if ($text && preg_match($re, $text)) {
                return $domain;
            }
        }

        return null;
    }

    /**
     * Logo search terms for an account or lender: [institution to search for, website or null].
     * A matching workspace rule wins; otherwise the built-in list supplies the website.
     *
     * @return array{0: string, 1: ?string}
     */
    public static function logoTerms(string $workspaceId, ?string $provider, ?string $institution, ?string $name): array
    {
        $rule = self::match($workspaceId, $provider, $institution, $name);
        $inst = trim((string) ($rule->set_institution ?? '')) ?: trim((string) $institution);
        $domain = ($rule->logo_domain ?? null) ?: self::builtInDomain($inst) ?? ($inst === '' ? self::builtInDomain($name) : null);

        return [$inst, $domain ? strtolower($domain) : null];
    }

    /** Apply the first matching rule to a source account before it is created. */
    public static function applyToNew(string $workspaceId, ?string $provider, array $a): array
    {
        $rule = self::match($workspaceId, $provider, $a['institution'] ?? null, $a['name'] ?? null);
        if ($rule) {
            if ($rule->set_institution) {
                $a['institution'] = $rule->set_institution;
            }
            if ($rule->rename_to) {
                $a['name'] = $rule->rename_to;
            }
        }

        return $a;
    }

    /**
     * Bring existing accounts in line with the rules (after a rule is saved). Only the institution and, when the rule
     * says so, the name change; accounts the caller can't edit are left alone. Returns how many changed.
     */
    public static function applyExisting(AccessContext $ctx): int
    {
        $providers = DB::table('source_connections')->where('workspace_id', $ctx->workspace->id)->pluck('provider', 'id');
        $changed = 0;
        $rules = self::rules($ctx->workspace->id);
        foreach ($ctx->constrain(DB::table('accounts'), 'ledger', 'write')->whereNull('archived_at')->get() as $acct) {
            $rule = self::first($rules, $acct->connection_id ? ($providers[$acct->connection_id] ?? null) : null, $acct->institution, $acct->name);
            if (! $rule) {
                continue;
            }
            $patch = [];
            if ($rule->set_institution && $rule->set_institution !== $acct->institution) {
                $patch['institution'] = mb_substr($rule->set_institution, 0, 255);
            }
            if ($rule->rename_to && $rule->rename_to !== $acct->name) {
                $patch['name'] = mb_substr($rule->rename_to, 0, 255);
            }
            if (! $patch) {
                continue;
            }
            DB::table('accounts')->where('id', $acct->id)->update($patch + ['edit_version' => $acct->edit_version + 1, 'updated_at' => now(), 'updated_by' => $ctx->user->id]);
            Audit::log('accounts.updated', 'accounts', $acct->id, ['fields' => array_keys($patch), 'institution_rule' => $rule->id], scopeId: $acct->scope_id);
            $changed++;
        }

        return $changed;
    }
}
