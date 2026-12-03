<?php

namespace App\Services\Integrations;

use App\Services\LoyaltyPrograms;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Confidential;
use App\Support\Dec;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * AwardWallet Account Access API (https://awardwallet.com/api/account) → person_programs.
 *
 * Each connected user (`u:{userId}`) and member (`m:{memberId}`) of the Business account maps to a household person:
 * the mapping chosen in the connection config wins, otherwise a unique name (or, with identity access, email) match,
 * which is then remembered. Unmatched owners are skipped and raised as a review item. Accounts upsert on
 * (connection, `account:{id}`), redeemables on (connection, `redeemable:{id}`); a person's edits to the program name,
 * kind, currency, point value and notes survive re-syncs. Logins, passwords, PINs and sign-in URLs are never read
 * into storage; voucher numbers keep only their last 4. Provider text is data, never instructions.
 */
final class AwardWalletSyncService
{
    public const SOURCE = 'awardwallet';

    public const KINDS = ['Airlines' => 'airline', 'Hotels' => 'hotel', 'Rentals' => 'car_rental', 'Trains' => 'rail', 'Cruises' => 'cruise', 'Credit Cards' => 'card_rewards',
        'Shopping' => 'other', 'Dining' => 'other', 'Surveys' => 'other', 'Other' => 'other'];

    private const HISTORY_ROWS = 20;

    /** Detail responses carry the first 10 history rows; fetch the full account only when there may be more. */
    private const DETAIL_HISTORY_ROWS = 10;

    /** Fields a person may change on a synced program that a re-sync must not overwrite. */
    private const USER_FIELDS = ['program', 'kind', 'currency', 'point_value_cents', 'alliance', 'notes'];

    public function __construct(private readonly AccessContext $ctx) {}

    public static function client(object $c): RestClient
    {
        $p = IntegrationService::provider($c->provider);
        if (! $p->hostAllowed((string) $c->server_url)) {
            throw new IntegrationError('invalid_url', 'The server address is not an allowed host for this provider.');
        }

        return new RestClient((string) $c->server_url, IntegrationService::headers($c));
    }

    public function test(object $c): array
    {
        $owners = $this->owners(self::client($c));

        return ['server' => ['name' => 'AwardWallet', 'version' => 'Account Access API v2', 'protocol' => 'rest'], 'owners' => count($owners),
            'accounts' => array_sum(array_column($owners, 'accounts')), 'tools' => [], 'tool_map' => null, 'missing' => []];
    }

    public function preview(object $c): array
    {
        $owners = $this->resolve($c, $this->owners(self::client($c)));
        $issues = [];
        foreach ($owners as $o) {
            if ($o['kind'] === 'user' && $o['accounts'] === 0 && $o['redeemables'] === 0) {
                $issues[] = "AwardWallet isn't sharing any of {$o['name']}'s accounts with this Business account. In AwardWallet open the connection (Share accounts below), "
                    .'select the accounts to share and turn on sharing new accounts by default, then run Preview again.';
            }
            if ($o['status'] === 'unmatched') {
                $issues[] = "No one here matches AwardWallet {$o['kind']} “{$o['name']}”. Choose the person below or their programs are skipped.";
            }
        }
        $preview = ['ok' => true, 'kind' => 'awardwallet', 'tool_map' => null, 'fetched_at' => now()->toIso8601String(), 'issues' => $issues,
            'owners' => array_map(fn ($o) => array_intersect_key($o, array_flip(['key', 'kind', 'name', 'accounts', 'redeemables', 'share_url', 'person_id', 'person_name', 'status', 'matched_by'])), $owners),
            'totals' => ['accounts' => array_sum(array_column($owners, 'accounts')), 'holdings' => 0, 'transactions' => 0]];
        DB::table('source_connections')->where('id', $c->id)->update(['last_preview' => json_encode($preview), 'last_sync_at' => now(), 'last_error' => null,
            'status' => $c->approved_at ? $c->status : 'needs_review', 'updated_at' => now()]);

        return ['preview' => true, 'owners' => count($owners)];
    }

    public function sync(object $c): array
    {
        if (! $c->approved_at) {
            throw new IntegrationError('not_approved', 'Approve the connection before syncing.');
        }
        $api = self::client($c);
        $owners = $this->resolve($c, $this->owners($api));
        $stats = ['programs_created' => 0, 'programs_updated' => 0, 'programs_linked' => 0, 'programs_archived' => 0, 'vouchers_created' => 0, 'vouchers_updated' => 0,
            'unmatched_owners' => 0, 'skipped_owners' => 0, 'account_errors' => 0, 'issues' => []];
        $seen = [];
        $complete = true;
        $remember = [];
        foreach ($owners as $o) {
            if ($o['status'] === 'ignored') {
                continue;
            }
            if ($o['status'] === 'unmatched') {
                $stats['unmatched_owners']++;
                $complete = false;
                $this->raiseUnmatched($c, $o);
                continue;
            }
            $person = $o['person'];
            if (! $this->ctx->can('household', 'write', $person->scope_id)) {
                $stats['skipped_owners']++;
                $stats['issues'][] = "You cannot edit {$person->display_name}'s programs; {$o['name']} was skipped.";
                $complete = false;
                continue;
            }
            if ($o['status'] === 'matched') {
                $remember[$o['key']] = $person->id;
            }
            $detail = $api->get(($o['kind'] === 'user' ? 'connectedUser/' : 'member/').$o['id']);
            $accounts = array_values(array_filter((array) ($detail['accounts'] ?? []), 'is_array'));
            $redeemables = array_values(array_filter((array) ($detail['redeemables'] ?? []), 'is_array'));
            $existing = DB::table('person_programs')->where('workspace_id', $this->ctx->workspace->id)->where('source_ref', $c->id)->whereNotNull('external_id')->get()->keyBy('external_id');
            $full = [];
            foreach ($accounts as $i => $a) {
                $id = self::intId($a['accountId'] ?? null);
                $row = $id ? ($existing['account:'.$id] ?? null) : null;
                $changed = self::dateTime($a['lastChangeDate'] ?? null);
                if (! $id || count((array) ($a['history'] ?? [])) < self::DETAIL_HISTORY_ROWS) {
                    continue;
                }
                if (! $row || ! $row->synced_at || ($changed && $changed > (string) $row->synced_at)) {
                    $one = $api->get('account/'.$id);
                    $acct = $one['account'] ?? null;
                    $acct = is_array($acct) && array_is_list($acct) ? ($acct[0] ?? null) : $acct;
                    $full[$i] = is_array($acct) ? $acct : $a;
                } else {
                    // Unchanged since the last sync: keep the fuller history already stored.
                    $full[$i] = ['history' => null] + $a;
                }
            }
            DB::transaction(function () use ($c, $person, $accounts, $redeemables, $full, &$seen, &$stats) {
                foreach ($accounts as $i => $a) {
                    $this->upsertAccount($c, $person, $full[$i] ?? $a, $seen, $stats);
                }
                foreach ($redeemables as $r) {
                    $this->upsertRedeemable($c, $person, $r, $seen, $stats);
                }
            });
            $this->resolveReview($c, $o['key']);
        }
        if ($complete) {
            $stats['programs_archived'] = DB::table('person_programs')->where('workspace_id', $this->ctx->workspace->id)->where('source', self::SOURCE)->where('source_ref', $c->id)
                ->whereNull('archived_at')->whereNotNull('external_id')->whereNotIn('external_id', $seen ?: ['-'])->update(['archived_at' => now(), 'updated_at' => now()]);
        }
        $set = ['last_sync_at' => now(), 'last_success_at' => now(), 'last_error' => null, 'status' => 'active', 'last_sync_stats' => json_encode($stats), 'updated_at' => now()];
        if ($remember) {
            $cfg = json_decode((string) DB::table('source_connections')->where('id', $c->id)->value('config'), true) ?: [];
            $cfg['person_map'] = $remember + (array) ($cfg['person_map'] ?? []);
            $set['config'] = json_encode($cfg);
        }
        DB::table('source_connections')->where('id', $c->id)->update($set);
        Audit::log('integration.synced', 'source_connection', $c->id, array_diff_key($stats, ['issues' => 1]), scopeId: $c->scope_id);

        return $stats;
    }

    /** @return list<array{key: string, kind: string, id: int, name: string, email: ?string, accounts: int, redeemables: int}> */
    private function owners(RestClient $api): array
    {
        $out = [];
        foreach ([['connectedUser', 'connectedUsers', 'userId', 'user', 'u'], ['member', 'members', 'memberId', 'member', 'm']] as [$path, $list, $idField, $kind, $prefix]) {
            foreach ((array) ($api->get($path)[$list] ?? []) as $x) {
                $id = is_array($x) ? self::intId($x[$idField] ?? null) : null;
                if (! $id) {
                    continue;
                }
                $out[] = ['key' => "{$prefix}:{$id}", 'kind' => $kind, 'id' => $id, 'name' => self::text($x['fullName'] ?? null, 120) ?? "AwardWallet {$kind} {$id}",
                    'email' => is_string($x['email'] ?? null) ? mb_strtolower(trim($x['email'])) : null,
                    'accounts' => count((array) ($x['accountsIndex'] ?? [])), 'redeemables' => count((array) ($x['redeemablesIndex'] ?? [])),
                    'share_url' => self::awUrl($x['editConnectionUrl'] ?? null)];
            }
        }

        return $out;
    }

    /** Attach the person each owner maps to: status mapped | matched | unmatched | ignored. */
    private function resolve(object $c, array $owners): array
    {
        $map = (array) ((json_decode((string) $c->config, true) ?: [])['person_map'] ?? []);
        $people = $this->ctx->constrain(DB::table('persons'), 'household')->whereNull('archived_at')->get(['id', 'scope_id', 'display_name', 'legal_name', 'email']);
        $byId = $people->keyBy('id');
        $byName = [];
        $byEmail = [];
        foreach ($people as $p) {
            foreach (array_unique(array_filter([self::norm($p->display_name), self::norm($p->legal_name)])) as $n) {
                $byName[$n][] = $p;
            }
            // Email is identity data: only a member who may read it can match on it.
            if ($this->ctx->can('identity', 'read', $p->scope_id) && ($e = Confidential::open($p->email))) {
                $byEmail[mb_strtolower(trim($e))][] = $p;
            }
        }
        foreach ($owners as &$o) {
            $choice = $map[$o['key']] ?? null;
            $person = null;
            $o['status'] = 'unmatched';
            $o['matched_by'] = null;
            if ($choice === 'ignore') {
                $o['status'] = 'ignored';
            } elseif (is_string($choice) && isset($byId[$choice])) {
                [$person, $o['status'], $o['matched_by']] = [$byId[$choice], 'mapped', 'chosen'];
            } elseif (count($byName[self::norm($o['name'])] ?? []) === 1) {
                [$person, $o['status'], $o['matched_by']] = [$byName[self::norm($o['name'])][0], 'matched', 'name'];
            } elseif ($o['email'] && count($byEmail[$o['email']] ?? []) === 1) {
                [$person, $o['status'], $o['matched_by']] = [$byEmail[$o['email']][0], 'matched', 'email'];
            }
            $o['person'] = $person;
            $o['person_id'] = $person?->id;
            $o['person_name'] = $person?->display_name;
        }
        unset($o);

        return $owners;
    }

    private function upsertAccount(object $c, object $person, array $a, array &$seen, array &$stats): void
    {
        $id = self::intId($a['accountId'] ?? null);
        $name = self::text($a['displayName'] ?? null, 255);
        if (! $id || ! $name) {
            return;
        }
        $ext = 'account:'.$id;
        $seen[] = $ext;
        $props = [];
        foreach ((array) ($a['properties'] ?? []) as $p) {
            if (is_array($p) && isset($p['kind']) && is_numeric($p['kind']) && ! isset($props[(int) $p['kind']])) {
                $props[(int) $p['kind']] = $p;
            }
        }
        $pv = fn (int $k) => self::text($props[$k]['value'] ?? null, 255);
        $kind = self::KINDS[(string) ($a['kind'] ?? '')] ?? 'other';
        $balanceText = (string) ($a['balance'] ?? '');
        $currency = str_starts_with(ltrim($balanceText), '$') ? 'dollars' : (Str::contains(mb_strtolower($balanceText), 'night') ? 'nights' : null);
        $error = (int) ($a['errorCode'] ?? 1);
        if (! in_array($error, [0, 1], true)) {
            $stats['account_errors']++;
        }
        $member = $pv(1);
        $vals = [
            'program' => $name, 'kind' => $kind, 'provider_code' => self::text($a['code'] ?? null, 64),
            'balance' => self::number($a['balanceRaw'] ?? null) ?? self::number($balanceText), 'balance_as_of' => self::date($a['lastRetrieveDate'] ?? null),
            'status_level' => $pv(3), 'status_rank' => isset($props[3]['rank']) && is_numeric($props[3]['rank']) ? (int) $props[3]['rank'] : null,
            'status_expires_on' => self::date($pv(15)), 'next_level' => $pv(9), 'points_to_next_level' => self::number($pv(10)), 'status_points' => self::number($pv(19)),
            'lifetime_points' => self::number($pv(4)), 'ytd_points' => self::number($pv(7)), 'member_since' => self::date($pv(5)), 'expiring_balance' => self::number($pv(6)),
            'points_expire_on' => self::date($a['expirationDate'] ?? null) ?? self::date($pv(2)), 'last_activity_on' => self::date($pv(13)),
            'sub_accounts' => json_encode(self::subAccounts($a['subAccounts'] ?? [])),
            'sync_error' => in_array($error, [0, 1], true) ? null : "AwardWallet could not update this account (error {$error}). Check it in AwardWallet.",
        ] + ($member !== null ? ['member_number' => encrypt($member, false)] : [])
            + (array_key_exists('history', $a) && $a['history'] === null ? [] : ['history' => Confidential::sealJson(self::history($a['history'] ?? []))]);
        $this->write($c, $person, $ext, $vals, ['currency' => $currency], $stats, 'programs');
    }

    private function upsertRedeemable(object $c, object $person, array $r, array &$seen, array &$stats): void
    {
        $id = self::intId($r['redeemableId'] ?? null);
        $type = self::text($r['type'] ?? null, 60) ?? 'Voucher';
        $program = self::text($r['programName'] ?? null, 180);
        if (! $id || ! $program) {
            return;
        }
        $ext = 'redeemable:'.$id;
        $seen[] = $ext;
        $unit = mb_strtolower((string) ($r['currencyName'] ?? ''));
        $amount = is_scalar($r['value'] ?? null) ? str_replace([',', '$', ' '], '', (string) $r['value']) : '';
        $dollars = $unit === '' || str_contains($unit, 'dollar') || str_contains($unit, 'usd');
        $currency = $dollars ? 'dollars' : (str_contains($unit, 'night') ? 'nights' : (str_contains($unit, 'mile') ? 'miles' : (str_contains($unit, 'point') ? 'points' : 'other')));
        $digits = preg_replace('/[^A-Za-z0-9]/', '', (string) ($r['cardNumber'] ?? ''));
        // Only the last 4 of a card or certificate number; the PIN is never read into storage.
        $vals = [
            'program' => mb_substr("{$program} {$type}", 0, 255), 'kind' => 'voucher', 'status_level' => $type,
            'face_value' => $dollars && is_numeric($amount) ? Dec::norm($amount, 2) : null,
            'balance' => ! $dollars ? self::number($amount) : null,
            'points_expire_on' => ! empty($r['neverExpires']) ? null : self::date($r['expirationDate'] ?? null),
            'card_last4' => $digits !== '' ? encrypt(substr($digits, -4), false) : null,
            'provider_code' => null, 'balance_as_of' => now()->toDateString(), 'sync_error' => null,
        ];
        $note = self::text($r['description'] ?? null, 2000);
        $this->write($c, $person, $ext, $vals, ['currency' => $currency, 'notes' => $note !== null ? Confidential::seal($note) : null], $stats, 'vouchers');
    }

    /** Insert or update one synced program; $initial values are only set on insert or while the person hasn't edited the row. */
    private function write(object $c, object $person, string $ext, array $vals, array $initial, array &$stats, string $stat): void
    {
        $row = DB::table('person_programs')->where('workspace_id', $this->ctx->workspace->id)->where('source_ref', $c->id)->where('external_id', $ext)->first()
            ?? $this->manualMatch($person, $vals);
        if ($row && $row->archived_at && $row->updated_by !== null) {
            return; // archived by a person: stays archived
        }
        $edited = $row && $row->updated_by !== null;
        if ($edited) {
            $vals = array_diff_key($vals, array_flip(self::USER_FIELDS));
        } else {
            $vals += array_filter($initial, fn ($v) => $v !== null);
        }
        $merged = array_merge($row ? (array) $row : [], $vals);
        // Defaults fill only empty values; the estimated value is re-derived on every sync.
        $vals = array_merge($vals, LoyaltyPrograms::derive(array_intersect_key($merged, array_flip(['kind', 'program', 'provider_code', 'currency', 'point_value_cents', 'balance', 'face_value', 'alliance']))));
        $vals += ['person_id' => $person->id, 'scope_id' => $person->scope_id, 'external_id' => $ext, 'source' => self::SOURCE, 'source_ref' => $c->id,
            'synced_at' => now(), 'archived_at' => null, 'updated_at' => now()];
        if ($row) {
            DB::table('person_programs')->where('id', $row->id)->update($vals + ['edit_version' => $row->edit_version + 1]);
            $row->external_id === null ? $stats['programs_linked']++ : $stats[$stat.'_updated']++;
        } else {
            DB::table('person_programs')->insert($vals + ['id' => (string) Str::ulid(), 'workspace_id' => $this->ctx->workspace->id, 'created_by' => $this->ctx->user->id,
                'created_at' => now(), 'edit_version' => 1]);
            $stats[$stat.'_created']++;
        }
    }

    /** A program the person entered by hand before connecting AwardWallet (same name, or same published program and kind). */
    private function manualMatch(object $person, array $vals): ?object
    {
        if ($vals['kind'] === 'voucher') {
            return null;
        }
        $candidates = DB::table('person_programs')->where('workspace_id', $this->ctx->workspace->id)->where('person_id', $person->id)->whereNull('archived_at')->whereNull('external_id')->get();
        $name = preg_replace('/[^a-z0-9]/', '', mb_strtolower($vals['program']));
        $exact = $candidates->filter(fn ($r) => preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $r->program)) === $name);
        if ($exact->count() === 1) {
            return $exact->first();
        }
        $pub = \App\Resources\Taxonomy::pointValue($vals['provider_code'] ?? null, $vals['program'])['key'] ?? null;
        $same = $pub ? $candidates->filter(fn ($r) => $r->kind === $vals['kind'] && (\App\Resources\Taxonomy::pointValue(null, $r->program)['key'] ?? null) === $pub) : collect();

        return $same->count() === 1 ? $same->first() : null;
    }

    private function raiseUnmatched(object $c, array $o): void
    {
        $dedup = 'awardwallet:'.$c->id.':'.$o['key'];
        DB::table('review_items')->insertOrIgnore([
            'id' => (string) Str::ulid(), 'workspace_id' => $this->ctx->workspace->id, 'scope_id' => $c->scope_id, 'domain' => 'household', 'kind' => 'integration_mapping',
            'subject_type' => 'source', 'subject_id' => $c->id, 'title' => mb_substr("Match AwardWallet {$o['kind']} “{$o['name']}” to a person", 0, 250),
            'reason' => "{$o['accounts']} loyalty account(s) from {$c->label} are not synced until you choose who they belong to in Integrations › {$c->label} (or ignore this {$o['kind']}).",
            'evidence' => json_encode(['connection_id' => $c->id, 'owner' => $o['key'], 'name' => $o['name'], 'accounts' => $o['accounts']]),
            'severity' => 'normal', 'status' => 'open', 'dedup_key' => $dedup, 'created_by' => $this->ctx->user->id, 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1,
        ]);
    }

    private function resolveReview(object $c, string $ownerKey): void
    {
        DB::table('review_items')->where('workspace_id', $this->ctx->workspace->id)->where('dedup_key', 'awardwallet:'.$c->id.':'.$ownerKey)->where('status', 'open')
            ->update(['status' => 'resolved', 'resolved_at' => now(), 'resolution' => json_encode(['note' => 'Mapped to a person']), 'updated_at' => now()]);
    }

    /**
     * Validate a person map from the UI: owner key => person id (visible to the caller), 'ignore', or null to go back to automatic matching.
     *
     * @return array<string, string>
     */
    public static function personMap(AccessContext $ctx, object $c, array $input): array
    {
        $map = (array) ((json_decode((string) $c->config, true) ?: [])['person_map'] ?? []);
        foreach ($input as $key => $value) {
            if (! is_string($key) || ! preg_match('/^[um]:\d{1,18}$/', $key)) {
                throw new ApiError('validation_failed', 'Unknown AwardWallet user or member. Run Preview to refresh the list.', 422, ['person_map' => ['unknown owner']]);
            }
            if ($value === null || $value === '') {
                unset($map[$key]);

                continue;
            }
            if ($value !== 'ignore' && ! (Str::isUlid((string) $value) && $ctx->constrain(DB::table('persons'), 'household', 'write')->whereNull('archived_at')->where('id', $value)->exists())) {
                throw new ApiError('validation_failed', 'Choose a person you can edit.', 422, ['person_map' => ['person not found']]);
            }
            $map[$key] = (string) $value;
            if ($value === 'ignore') {
                DB::table('review_items')->where('workspace_id', $ctx->workspace->id)->where('dedup_key', 'awardwallet:'.$c->id.':'.$key)->where('status', 'open')
                    ->update(['status' => 'dismissed', 'resolved_at' => now(), 'resolution' => json_encode(['note' => 'Ignored']), 'updated_at' => now()]);
            }
        }

        return $map;
    }

    private static function subAccounts(mixed $subs): array
    {
        $out = [];
        foreach (array_slice(array_values(array_filter((array) $subs, 'is_array')), 0, 50) as $s) {
            $out[] = ['id' => self::intId($s['subAccountId'] ?? null), 'name' => self::text($s['displayName'] ?? null, 160), 'balance' => self::number($s['balanceRaw'] ?? null) ?? self::number($s['balance'] ?? null),
                'balance_text' => self::text($s['balance'] ?? null, 40), 'expires_on' => self::date($s['expirationDate'] ?? null), 'last_change' => self::text($s['lastDetectedChange'] ?? null, 40)];
        }

        return $out;
    }

    private static function history(mixed $rows): array
    {
        $out = [];
        foreach (array_slice(array_values(array_filter((array) $rows, 'is_array')), 0, self::HISTORY_ROWS) as $h) {
            $f = [];
            foreach ((array) ($h['fields'] ?? []) as $x) {
                if (is_array($x) && is_string($x['code'] ?? null)) {
                    $f[$x['code']] ??= $x['value'] ?? null;
                }
            }
            $out[] = ['date' => self::date($f['PostingDate'] ?? null), 'description' => self::text($f['Description'] ?? null, 200), 'amount' => self::number($f['Miles'] ?? null),
                'bonus' => self::number($f['Bonus'] ?? null), 'info' => self::text($f['Info'] ?? null, 80)];
        }

        return $out;
    }

    /** Only AwardWallet's own https pages are passed to the browser as links. */
    private static function awUrl(mixed $v): ?string
    {
        return is_string($v) && preg_match('#^https://([a-z0-9-]+\.)*awardwallet\.com/#i', $v) ? mb_substr($v, 0, 500) : null;
    }

    private static function norm(?string $name): string
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^\p{L}\p{N} ]/u', '', mb_strtolower((string) $name))));
    }

    private static function intId(mixed $v): ?int
    {
        return (is_int($v) || (is_string($v) && ctype_digit($v))) && (int) $v > 0 ? (int) $v : null;
    }

    /** "146,780" / "+750" / 146780.0 → int; null when not a number. */
    private static function number(mixed $v): ?int
    {
        if (is_int($v) || is_float($v)) {
            return (int) round($v);
        }
        if (! is_string($v)) {
            return null;
        }
        $s = preg_replace('/[,\s$]/', '', $v);

        return preg_match('/^[+-]?\d{1,15}(\.\d+)?$/', $s) ? (int) round((float) $s) : null;
    }

    private static function text(mixed $v, int $max): ?string
    {
        if (! is_scalar($v)) {
            return null;
        }
        $s = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $v) ?? '');

        return $s === '' ? null : mb_substr($s, 0, $max);
    }

    private static function date(mixed $v): ?string
    {
        if (! is_string($v) || trim($v) === '' || ! preg_match('/\d/', $v)) {
            return null;
        }
        try {
            $d = Carbon::parse(trim($v));
        } catch (\Throwable) {
            return null;
        }

        return $d->year >= 1900 && $d->year <= 2200 ? $d->toDateString() : null;
    }

    private static function dateTime(mixed $v): ?string
    {
        try {
            return is_string($v) && $v !== '' ? Carbon::parse($v)->utc()->format('Y-m-d H:i:s') : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
