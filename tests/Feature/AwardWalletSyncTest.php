<?php

namespace Tests\Feature;

use App\Jobs\JobService;
use App\Jobs\RunnerClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** AwardWallet Account Access API → person_programs (fictional "Example" family; fake API). */
class AwardWalletSyncTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'aw_example_key_123';

    private array $calls = [];

    private array $accounts = [];

    private array $memberAccounts = [5003];

    private bool $noneShared = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['legacy.features.connector_awardwallet_api' => true]);
        $history = fn (int $n) => array_map(fn ($i) => ['fields' => [
            ['name' => 'Date', 'code' => 'PostingDate', 'value' => now()->subDays($i)->format('n/j/y')],
            ['name' => 'Description', 'code' => 'Description', 'value' => "Example stay {$i}"],
            ['name' => 'Points', 'code' => 'Miles', 'value' => '+1,000'],
        ]], range(1, $n));
        $this->accounts = [
            5001 => ['accountId' => 5001, 'code' => 'delta', 'displayName' => 'Delta Air Lines (SkyMiles)', 'kind' => 'Airlines', 'login' => 'exampleone_login',
                'autologinUrl' => 'https://business.awardwallet.com/account/redirect?ID=5001', 'balance' => '100,000', 'balanceRaw' => 100000, 'owner' => 'Example One', 'errorCode' => 1,
                'lastDetectedChange' => '+1,000', 'expirationDate' => now()->addDays(60)->format('Y-m-d').'T00:00:00+00:00', 'lastRetrieveDate' => now()->subDay()->toIso8601String(),
                'lastChangeDate' => now()->subDays(2)->toIso8601String(),
                'properties' => [
                    ['name' => 'Account number', 'value' => 'EX123', 'kind' => 1], ['name' => 'Status', 'value' => 'Gold Medallion', 'kind' => 3, 'rank' => 2],
                    ['name' => 'Status expiration', 'value' => now()->addDays(40)->format('Y-m-d'), 'kind' => 15], ['name' => 'Next level', 'value' => 'Platinum Medallion', 'kind' => 9],
                    ['name' => 'MQDs needed', 'value' => '3,000', 'kind' => 10], ['name' => 'MQDs', 'value' => '9,000', 'kind' => 19], ['name' => 'Lifetime miles', 'value' => '1,234,567', 'kind' => 4],
                    ['name' => 'Member since', 'value' => '20 Jun 2013', 'kind' => 5], ['name' => 'Expiring', 'value' => '1,500', 'kind' => 6], ['name' => 'YTD', 'value' => '22,000', 'kind' => 7],
                    ['name' => 'Custom', 'value' => 'ignored'],
                ],
                'subAccounts' => [['subAccountId' => 77, 'displayName' => 'Example Upgrade Certificates', 'balance' => '2', 'balanceRaw' => 2]],
                'history' => $history(2)],
            5002 => ['accountId' => 5002, 'code' => 'marriott', 'displayName' => 'Marriott Bonvoy', 'kind' => 'Hotels', 'login' => 'exampleone_login', 'balance' => '50,000', 'balanceRaw' => 50000,
                'errorCode' => 2, 'lastChangeDate' => now()->subDay()->toIso8601String(), 'properties' => [['name' => 'Status', 'value' => 'Member', 'kind' => 3, 'rank' => 0],
                    ['name' => 'Status expiration', 'value' => now()->addDays(10)->format('Y-m-d'), 'kind' => 15]],
                'history' => $history(10)],
            5003 => ['accountId' => 5003, 'code' => 'hhonors', 'displayName' => 'Hilton Honors', 'kind' => 'Hotels', 'balance' => '20,000', 'balanceRaw' => 20000, 'errorCode' => 1],
        ];
        Http::fake(fn (Request $r) => $this->fake($r));
    }

    private function fake(Request $r)
    {
        $u = parse_url($r->url());
        $this->calls[] = $u['path'];
        if ($u['host'] !== 'business.awardwallet.com') {
            return Http::response('unexpected '.$r->url(), 500);
        }
        if (($r->header('X-Authentication')[0] ?? '') !== self::KEY) {
            return Http::response(['error' => 'Invalid API key'], 401);
        }
        $path = substr($u['path'], strlen('/api/export/v2/'));
        $index = fn (array $ids) => array_map(fn ($id) => ['accountId' => $id, 'lastChangeDate' => '2026-11-01T00:00:00+00:00'], $ids);

        return Http::response(match (true) {
            $path === 'connectedUser' && $this->noneShared => ['connectedUsers' => [['userId' => 101, 'fullName' => 'Example One', 'accountsSharedByDefault' => false, 'accountsIndex' => [],
                'redeemablesIndex' => [], 'editConnectionUrl' => 'https://awardwallet.com/connections/101/edit']]],
            $path === 'connectedUser' => ['connectedUsers' => [['userId' => 101, 'fullName' => 'Example  One', 'email' => 'one@example.test', 'status' => 'Plus', 'connectionType' => 'Connected',
                'accountsAccessLevel' => 'Full control', 'accountsIndex' => $index([5001, 5002]), 'redeemablesIndex' => [['redeemableId' => 9001]]]]],
            $path === 'member' => ['members' => [['memberId' => 202, 'fullName' => 'Example Stranger', 'email' => 'stranger@example.test', 'accountsIndex' => $index([5003])]]],
            $path === 'connectedUser/101' => ['userId' => 101, 'fullName' => 'Example One', 'accounts' => [$this->accounts[5001], $this->accounts[5002]],
                'redeemables' => [['redeemableId' => 9001, 'type' => 'Gift Card', 'programName' => 'Example Coffee', 'description' => 'Birthday gift', 'value' => '50', 'currencyName' => 'US Dollars',
                    'expirationDate' => now()->addDays(10)->format('Y-m-d').'T00:00:00+00:00', 'neverExpires' => false, 'programCategory' => 'Dining',
                    'cardNumber' => '6011-0000-0000-1234', 'pin' => 'Q7PIN']]],
            $path === 'member/202' => ['memberId' => 202, 'fullName' => 'Example Stranger', 'accounts' => array_map(fn ($a) => $this->accounts[$a], $this->memberAccounts), 'redeemables' => []],
            $path === 'account/5002' => ['account' => [array_merge($this->accounts[5002], ['history' => array_fill(0, 25, $this->accounts[5002]['history'][0])])]],
            default => ['error' => 'not found'],
        }, str_starts_with($path, 'account/') && $path !== 'account/5002' ? 404 : 200);
    }

    private function work(): void
    {
        $jobs = app(JobService::class);
        foreach (['interactive', 'bulk'] as $q) {
            while ($job = $jobs->claim($q)) {
                $jobs->execute($job, app(RunnerClient::class));
            }
        }
    }

    public function test_sync_maps_people_upserts_programs_values_them_and_never_stores_secrets(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $one = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example One'])->assertCreated()->json('data.id');
        $two = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Two'])->assertCreated()->json('data.id');
        // A program entered by hand before connecting is linked, not duplicated.
        $manual = $this->send('POST', $this->wsUrl($ws, 'r/person_programs'), ['scope_id' => $joint->id, 'person_id' => $one, 'kind' => 'hotel', 'program' => 'Marriott Bonvoy'])
            ->assertCreated()->json('data');
        $this->assertSame(['points', '0.70000000'], [$manual['currency'], $manual['point_value_cents']], 'defaults from the published valuation table');

        $catalog = collect($this->getJson($this->wsUrl($ws, 'integrations'))->assertOk()->json('data.providers'))->firstWhere('provider', 'awardwallet');
        $this->assertSame(['rest', 'household', true], [$catalog['transport'], $catalog['target'], $catalog['enabled']]);

        $id = $this->send('POST', $this->wsUrl($ws, 'integrations'), ['provider' => 'awardwallet', 'scope_id' => $joint->id])->assertCreated()->json('data.id');
        $this->send('POST', $this->wsUrl($ws, "integrations/{$id}/key"), ['key' => 'aw_wrong_key_000'])->assertOk();
        $this->send('POST', $this->wsUrl($ws, "integrations/{$id}/test"))->assertStatus(502)->assertJsonPath('error.code', 'integration_unauthorized');
        $this->send('POST', $this->wsUrl($ws, "integrations/{$id}/key"), ['key' => self::KEY])->assertOk();
        $this->send('POST', $this->wsUrl($ws, "integrations/{$id}/test"))->assertOk()->assertJsonPath('data.owners', 2);
        $this->send('POST', $this->wsUrl($ws, "integrations/{$id}/preview"))->assertStatus(202);
        $this->work();
        $c = $this->getJson($this->wsUrl($ws, "integrations/{$id}"))->assertOk()->json('data');
        $owners = collect($c['last_preview']['owners'])->keyBy('key');
        $this->assertSame(['matched', $one, 'name'], [$owners['u:101']['status'], $owners['u:101']['person_id'], $owners['u:101']['matched_by']]);
        $this->assertSame('unmatched', $owners['m:202']['status']);
        $this->assertCount(1, $c['last_preview']['issues']);

        $this->send('POST', $this->wsUrl($ws, "integrations/{$id}/approve"))->assertOk();
        $this->work();
        $this->assertNotContains('/api/export/v2/member/202', $this->calls, 'an unmatched member is not fetched');
        $this->assertContains('/api/export/v2/account/5002', $this->calls, 'truncated history is fetched in full');
        $this->assertNotContains('/api/export/v2/account/5001', $this->calls);

        $rows = DB::table('person_programs')->whereNull('archived_at')->get()->keyBy('external_id');
        $this->assertSame(['account:5001', 'account:5002', 'redeemable:9001'], $rows->keys()->sort()->values()->all());
        $this->assertSame($manual['id'], $rows['account:5002']->id, 'the hand-entered program was linked');
        $delta = $this->getJson($this->wsUrl($ws, 'r/person_programs/'.$rows['account:5001']->id))->assertOk()->json('data');
        $this->assertSame([$one, 'airline', 'Delta Air Lines (SkyMiles)', 'EX123', 'Gold Medallion', 2, 100000, 'miles', '1.20000000', '1200.0000', 'SkyTeam'],
            [$delta['person_id'], $delta['kind'], $delta['program'], $delta['member_number'], $delta['status_level'], $delta['status_rank'], $delta['balance'], $delta['currency'],
                $delta['point_value_cents'], $delta['estimated_value'], $delta['alliance']]);
        $this->assertSame(['Platinum Medallion', 3000, 9000, 1234567, 22000, 1500, '2013-06-20'], [$delta['next_level'], $delta['points_to_next_level'], $delta['status_points'],
            $delta['lifetime_points'], $delta['ytd_points'], $delta['expiring_balance'], $delta['member_since']]);
        $this->assertSame([now()->addDays(60)->toDateString(), now()->addDays(40)->toDateString()], [$delta['points_expire_on'], $delta['status_expires_on']]);
        $this->assertSame(['awardwallet', $id, 'delta'], [$delta['source'], $delta['source_ref'], $delta['provider_code']]);
        $this->assertSame('Example Upgrade Certificates', $delta['sub_accounts'][0]['name']);
        $this->assertSame(['Example stay 1', 1000], [$delta['history'][0]['description'], $delta['history'][0]['amount']]);
        $hotel = $this->getJson($this->wsUrl($ws, 'r/person_programs/'.$rows['account:5002']->id))->json('data');
        $this->assertCount(20, $hotel['history'], 'keeps the last 20 activity rows');
        $this->assertSame('350.0000', $hotel['estimated_value']);
        $this->assertStringContainsString('could not update', $hotel['sync_error']);
        $voucher = $this->getJson($this->wsUrl($ws, 'r/person_programs/'.$rows['redeemable:9001']->id))->json('data');
        $this->assertSame(['voucher', 'Example Coffee Gift Card', 'Gift Card', '50.0000', '50.0000', 'dollars', '1234'],
            [$voucher['kind'], $voucher['program'], $voucher['status_level'], $voucher['face_value'], $voucher['estimated_value'], $voucher['currency'], $voucher['card_last4']]);

        // Secrets never reach storage: logins, PINs, full card numbers, sign-in links, the API key.
        $stored = json_encode([DB::table('person_programs')->get(), DB::table('source_connections')->get(['config', 'last_preview', 'last_sync_stats', 'last_error']),
            DB::table('review_items')->get(), DB::table('audit_events')->get()]);
        $shown = json_encode($this->getJson($this->wsUrl($ws, 'r/person_programs?full=1'))->assertOk()->json('data'));
        $this->assertStringContainsString('Birthday gift', $shown);
        foreach (['exampleone_login', 'Q7PIN', '6011-0000', '60110000', 'autologin', 'redirect?ID', self::KEY, 'one@example.test'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored, "{$secret} must not be stored");
            $this->assertStringNotContainsString($secret, $shown, "{$secret} must not be shown");
        }
        $this->assertStringNotContainsString('Example stay', json_encode(DB::table('person_programs')->pluck('history')), 'activity history is sealed at rest');

        // The unmatched member is a decision to review (and an action item).
        $review = DB::table('review_items')->where('kind', 'integration_mapping')->first();
        $this->assertSame(['open', 'source', $id], [$review->status, $review->subject_type, $review->subject_id]);
        $items = collect($this->getJson($this->wsUrl($ws, 'action-items'))->assertOk()->json('data'))->keyBy('key');
        $this->assertArrayHasKey("review:{$review->id}", $items->all());
        $this->assertSame(['points_expiring', '18.00'], [$items['program_points:'.$delta['id']]['kind'], $items['program_points:'.$delta['id']]['amount']]);
        $this->assertSame('status_expiring', $items['program_status:'.$delta['id']]['kind']);
        $this->assertArrayNotHasKey('program_status:'.$hotel['id'], $items->all(), 'base status (rank 0) is not an expiring status');
        $this->assertSame(['redeemable_expiring', 'now'], [$items['program_redeemable:'.$voucher['id']]['kind'], $items['program_redeemable:'.$voucher['id']]['urgency']]);
        $this->assertSame('family', $items['program_points:'.$delta['id']]['category']);

        // A person sets their own point value; re-syncs are idempotent and keep it.
        $this->send('PATCH', $this->wsUrl($ws, 'r/person_programs/'.$delta['id']), ['point_value_cents' => '1.5'], ['If-Match' => '"'.$delta['edit_version'].'"'])
            ->assertOk()->assertJsonPath('data.estimated_value', '1500.0000');
        $this->accounts[5001]['balanceRaw'] = 110000;
        $this->send('POST', $this->wsUrl($ws, "integrations/{$id}/sync"))->assertStatus(202);
        $this->work();
        $this->assertSame(3, DB::table('person_programs')->whereNull('archived_at')->count());
        $stats = json_decode((string) DB::table('source_connections')->where('id', $id)->value('last_sync_stats'), true);
        $this->assertSame([0, 2, 0, 1, 1], [$stats['programs_created'], $stats['programs_updated'], $stats['programs_archived'], $stats['vouchers_updated'], $stats['unmatched_owners']]);
        $delta = $this->getJson($this->wsUrl($ws, 'r/person_programs/'.$delta['id']))->json('data');
        $this->assertSame([110000, '1.50000000', '1650.0000'], [$delta['balance'], $delta['point_value_cents'], $delta['estimated_value']]);
        $this->assertSame(1, DB::table('review_items')->where('kind', 'integration_mapping')->count(), 'no duplicate review item');
        $this->assertCount(20, $this->getJson($this->wsUrl($ws, 'r/person_programs/'.$hotel['id']))->json('data.history'), 'unchanged account keeps its full history');
        $this->assertSame(['u:101' => $one], json_decode((string) DB::table('source_connections')->where('id', $id)->value('config'), true)['person_map'], 'the name match is remembered');

        // Map the member to a person: their programs sync and the review item resolves.
        $c = $this->getJson($this->wsUrl($ws, "integrations/{$id}"))->json('data');
        $this->send('PATCH', $this->wsUrl($ws, "integrations/{$id}"), ['person_map' => ['m:202' => 'not-a-person']], ['If-Match' => (string) $c['edit_version']])->assertStatus(422);
        $this->send('PATCH', $this->wsUrl($ws, "integrations/{$id}"), ['person_map' => ['m:202' => $two]], ['If-Match' => (string) $c['edit_version']])
            ->assertOk()->assertJsonPath('data.person_map.m:202', $two);
        $this->send('POST', $this->wsUrl($ws, "integrations/{$id}/sync"))->assertStatus(202);
        $this->work();
        $hilton = DB::table('person_programs')->where('external_id', 'account:5003')->first();
        $this->assertSame([$two, '80.00'], [$hilton->person_id, number_format((float) $hilton->estimated_value, 2)]);
        $this->assertSame('resolved', DB::table('review_items')->where('id', $review->id)->value('status'));

        // An account removed in AwardWallet is archived once every owner synced.
        $this->memberAccounts = [];
        $this->send('POST', $this->wsUrl($ws, "integrations/{$id}/sync"))->assertStatus(202);
        $this->work();
        $this->assertNotNull(DB::table('person_programs')->where('external_id', 'account:5003')->value('archived_at'));
    }

    public function test_programs_need_household_access_and_values_stay_out_of_net_worth(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $one = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example One'])->json('data.id');
        $p = $this->send('POST', $this->wsUrl($ws, 'r/person_programs'), ['scope_id' => $joint->id, 'person_id' => $one, 'kind' => 'card_rewards', 'program' => 'Chase Ultimate Rewards',
            'balance' => 10000])->assertCreated()->json('data');
        $this->assertSame(['points', '2.10000000', '210.0000'], [$p['currency'], $p['point_value_cents'], $p['estimated_value']]);
        $this->send('POST', $this->wsUrl($ws, 'r/person_programs'), ['scope_id' => $joint->id, 'person_id' => $one, 'kind' => 'card_rewards', 'program' => 'X', 'estimated_value' => '99'])
            ->assertCreated()->assertJsonPath('data.estimated_value', null);
        $before = $this->getJson($this->wsUrl($ws, 'net-worth'))->json('data.net_worth');
        $this->send('POST', $this->wsUrl($ws, 'r/person_programs'), ['scope_id' => $joint->id, 'person_id' => $one, 'kind' => 'airline', 'program' => 'United MileagePlus', 'balance' => 500000])->assertCreated();
        $this->assertSame($before, $this->getJson($this->wsUrl($ws, 'net-worth'))->json('data.net_worth'));

        $other = $this->makeUser('member-without-grants');
        $this->addMember($ws, $other);
        $this->signIn($other)->getJson($this->wsUrl($ws, 'r/person_programs/'.$p['id']))->assertNotFound();
        $this->signIn($other)->send('POST', $this->wsUrl($ws, 'integrations'), ['provider' => 'awardwallet', 'scope_id' => $joint->id])->assertForbidden();
    }

    public function test_preview_explains_when_awardwallet_shares_no_accounts(): void
    {
        $this->noneShared = true;
        $this->memberAccounts = [];
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example One'])->assertCreated();
        $id = $this->send('POST', $this->wsUrl($ws, 'integrations'), ['provider' => 'awardwallet', 'scope_id' => $joint->id])->assertCreated()->json('data.id');
        $this->send('POST', $this->wsUrl($ws, "integrations/{$id}/key"), ['key' => self::KEY])->assertOk();
        $this->send('POST', $this->wsUrl($ws, "integrations/{$id}/preview"))->assertStatus(202);
        $this->work();
        $p = $this->getJson($this->wsUrl($ws, "integrations/{$id}"))->assertOk()->json('data.last_preview');
        $owner = collect($p['owners'])->firstWhere('key', 'u:101');
        $this->assertSame([0, 'https://awardwallet.com/connections/101/edit'], [$owner['accounts'], $owner['share_url']]);
        $this->assertStringContainsString("isn't sharing any of Example One's accounts", implode(' ', $p['issues']));
    }
}
