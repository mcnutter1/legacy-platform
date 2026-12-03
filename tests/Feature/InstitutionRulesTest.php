<?php

namespace Tests\Feature;

use App\Services\Integrations\InstitutionRules;
use App\Services\Media\MediaService;
use App\Support\AccessContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Institution rules: renaming/re-branding what a data source calls an institution, and the logo website it implies. */
class InstitutionRulesTest extends TestCase
{
    use RefreshDatabase;

    public function test_built_in_names_get_the_right_logo_website_without_changing_data(): void
    {
        $u = $this->makeUser('owner');
        [$ws] = $this->makeWorkspace($u);
        $terms = fn (?string $inst, string $name) => InstitutionRules::logoTerms($ws->id, 'monarch', $inst, $name);

        $this->assertSame(['E*TRADE from Morgan Stanley', 'etrade.com'], $terms('E*TRADE from Morgan Stanley', 'Example Savings'));
        $this->assertSame(['Apple Card, Cash, and Savings', 'apple.com'], $terms('Apple Card, Cash, and Savings', 'Apple Cash'));
        $this->assertSame(['Third Federal Savings & Loan Association', 'thirdfederal.com'], $terms('Third Federal Savings & Loan Association', 'Example HELOC'));
        $this->assertSame(['', 'schwab.com'], $terms(null, 'Schwabb Retirement - Example'), 'no institution: the account name is used');
        $this->assertSame(['Applebee Credit Union', null], $terms('Applebee Credit Union', 'Example'));
        $this->assertSame(['', null], $terms(null, "Example's Wealth"));
    }

    public function test_a_rule_renames_matching_accounts_sets_the_institution_and_drives_the_logo_lookup(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $acct = $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example Wholesale Mortgage', 'kind' => 'mortgage'])->assertCreated()->json('data.id');
        $other = $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example Checking', 'institution' => 'Example Bank', 'kind' => 'checking'])->assertCreated()->json('data.id');

        $this->send('POST', $this->wsUrl($ws, 'r/institution_rules'), ['match_text' => 'example wholesale', 'logo_domain' => 'example.com/'])->assertStatus(422);
        $rule = $this->send('POST', $this->wsUrl($ws, 'r/institution_rules'), ['match_text' => 'example wholesale', 'match_field' => 'name', 'set_institution' => 'Example Servicing Co',
            'logo_domain' => 'exampleservicing.com', 'rename_to' => 'Example Servicing Mortgage'])->assertCreated()->json('data.id');

        $a = DB::table('accounts')->find($acct);
        $this->assertSame(['Example Servicing Mortgage', 'Example Servicing Co', 2], [$a->name, $a->institution, (int) $a->edit_version]);
        $this->assertSame(['Example Checking', 'Example Bank'], [DB::table('accounts')->find($other)->name, DB::table('accounts')->find($other)->institution], 'non-matching accounts are untouched');
        $this->assertTrue(DB::table('audit_events')->where('action', 'accounts.updated')->where('subject_id', $acct)->exists());
        $this->assertTrue(DB::table('compute_jobs')->where('type', 'media.resolve')->exists(), 'logos are looked up again');

        // The renamed account no longer contains the match text, but its logo terms follow the rule's result.
        $d = $this->getJson($this->wsUrl($ws, "media/subjects/accounts/{$acct}"))->assertOk()->json('data');
        $this->assertSame('Example Servicing Co', $d['query']);

        // Pausing the rule leaves the data as it is (sync never rewrites it) but stops it applying.
        $this->send('PATCH', $this->wsUrl($ws, "r/institution_rules/{$rule}"), ['active' => false], ['If-Match' => '1'])->assertOk();
        $this->assertNull(InstitutionRules::match($ws->id, null, null, 'Example Wholesale Mortgage'));
    }

    public function test_new_synced_accounts_follow_rules_for_their_provider_only(): void
    {
        $u = $this->makeUser('owner');
        [$ws] = $this->makeWorkspace($u);
        DB::table('institution_rules')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'match_text' => 'Old Lender', 'match_field' => 'either',
            'provider' => 'monarch', 'set_institution' => 'New Lender', 'rename_to' => null, 'position' => 1, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);

        $src = ['name' => 'Old Lender Loan', 'institution' => null];
        $this->assertSame(['name' => 'Old Lender Loan', 'institution' => 'New Lender'], InstitutionRules::applyToNew($ws->id, 'monarch', $src));
        $this->assertSame($src, InstitutionRules::applyToNew($ws->id, 'snowball', $src), 'a provider-specific rule ignores other sources');
    }

    public function test_automatic_logo_search_words_are_not_frozen_into_the_record(): void
    {
        Http::fake(['*' => Http::response('', 404)]);
        $u = $this->makeUser('owner');
        [$ws, $m, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $acct = $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example Brokerage', 'institution' => 'Example Securities', 'kind' => 'brokerage'])
            ->assertCreated()->json('data.id');
        $ctx = new AccessContext($u, $ws, $m);
        app()->instance(AccessContext::class, $ctx);
        (new MediaService($ctx))->resolve('accounts', DB::table('accounts')->find($acct));
        $rm = DB::table('record_media')->where('subject_id', $acct)->first();
        $this->assertSame([null, null], [$rm->query, $rm->domain], 'only the owner\'s own search words are stored');

        DB::table('accounts')->where('id', $acct)->update(['institution' => 'E*TRADE from Morgan Stanley']);
        $d = (new MediaService($ctx))->detail('accounts', $acct);
        $this->assertSame(['E*TRADE from Morgan Stanley', 'etrade.com'], [$d['query'], $d['domain']], 'a changed institution changes the search');
    }
}
