<?php

namespace Tests\Feature;

use App\Jobs\JobService;
use App\Jobs\RunnerClient;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Reports\PackageFormat;
use App\Services\Reports\Packages;
use App\Services\VaultService;
use App\Support\AccessContext;
use App\Support\ApiError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use ZipArchive;

/** Every report package builds against the synthetic demo family, prints names rather than ids, and ships a PDF. */
class ReportPackagesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $ws;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('legacy:demo', ['uid' => 'demo-owner'])->assertSuccessful();
        $this->user = User::where('central_principal_id', 'demo-owner')->firstOrFail();
        $this->ws = Membership::where('user_id', $this->user->id)->firstOrFail()->workspace_id;
    }

    private function ctx(): AccessContext
    {
        $m = Membership::where('user_id', $this->user->id)->where('workspace_id', $this->ws)->firstOrFail();

        return new AccessContext($this->user, Workspace::findOrFail($this->ws), $m);
    }

    public function test_every_package_builds_with_readable_sections(): void
    {
        $scope = DB::table('scopes')->where('workspace_id', $this->ws)->where('kind', 'joint')->value('id');
        $policy = DB::table('insurance_policies')->where('workspace_id', $this->ws)->where('kind', 'homeowners')->value('id');
        $this->signIn($this->user);
        if ($policy) {
            $claim = $this->send('POST', $this->wsUrl($this->ws, 'r/insurance_claims'), ['scope_id' => $scope, 'policy_id' => $policy, 'loss_date' => now()->subDays(10)->toDateString(),
                'description' => 'Example storm damage', 'cause' => 'storm'])->assertCreated()->json('data.id');
            $this->send('POST', $this->wsUrl($this->ws, 'r/claim_items'), ['scope_id' => $scope, 'claim_id' => $claim, 'category' => 'other_structures', 'description' => 'Example fence', 'claimed_amount' => '4000'])->assertCreated();
        }
        $ctx = $this->ctx();
        app()->instance(AccessContext::class, $ctx);
        $built = [];
        foreach (array_keys(Packages::KINDS) as $kind) {
            try {
                $pkg = (new Packages($ctx))->build($kind, ['year' => (int) now()->year - 1], now()->toDateString());
            } catch (ApiError $e) {
                // Packages that need a prerequisite (a year-close snapshot, a binder) say so instead of failing.
                $this->assertContains($e->getMessage(), [((int) now()->year - 1 > 0 ? 'Build the '.(now()->year - 1).' year-close snapshot first.' : ''), 'Create an emergency binder on the Governance page first.', 'Scenario not found.'], $kind);

                continue;
            }
            $built[] = $kind;
            $this->assertNotEmpty($pkg['sections'], $kind);
            $this->assertNotEmpty($pkg['highlights'], $kind);
            foreach ($pkg['sections'] as $name => $s) {
                $this->assertArrayHasKey('title', $s, "{$kind}.{$name}");
                foreach (array_slice($s['rows'], 0, 20) as $row) {
                    foreach ($row as $col => $v) {
                        $this->assertFalse(is_string($v) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $v) === 1, "{$kind}.{$name}.{$col} prints an id");
                    }
                }
                PackageFormat::table($s['rows']);
            }
        }
        $this->assertContains('insurance_review', $built);
        $this->assertContains('real_estate_portfolio', $built);
        $this->assertContains('action_plan', $built);
        if ($policy) {
            $review = (new Packages($ctx))->build('insurance_review', [], now()->toDateString());
            $this->assertSame('Example fence', $review['sections']['claim_breakdown']['rows'][0]['item']);
        }
    }

    public function test_package_zip_has_a_pdf_csvs_and_manifest_and_the_pdf_downloads_alone(): void
    {
        $scope = DB::table('scopes')->where('workspace_id', $this->ws)->where('kind', 'joint')->value('id');
        $id = $this->signIn($this->user)->send('POST', $this->wsUrl($this->ws, 'reports'), ['kind' => 'insurance_review', 'scope_id' => $scope])->assertStatus(202)->json('data.manifest_id');
        $jobs = app(JobService::class);
        while ($job = $jobs->claim('interactive') ?? $jobs->claim('bulk')) {
            $jobs->execute($job, app(RunnerClient::class));
        }
        $m = DB::table('report_manifests')->find($id);
        $this->assertSame('ready', $m->status);
        $this->assertNotNull($m->pdf_document_id);

        $vault = app(VaultService::class);
        $zipBytes = $vault->decrypt(DB::table('document_versions')->where('document_id', $m->document_id)->first());
        $path = tempnam(sys_get_temp_dir(), 'zt');
        file_put_contents($path, $zipBytes);
        $zip = new ZipArchive;
        $zip->open($path);
        $names = array_map(fn ($i) => $zip->getNameIndex($i), range(0, $zip->numFiles - 1));
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        $zip->close();
        @unlink($path);
        $this->assertNotEmpty(preg_grep('/\.pdf$/', $names));
        $this->assertContains('tables/recommendations.csv', $names);
        $this->assertSame('insurance_review', $manifest['kind']);
        $this->assertNotEmpty($manifest['highlights']);
        $pdf = $vault->decrypt(DB::table('document_versions')->where('document_id', $m->pdf_document_id)->first());
        $this->assertStringStartsWith('%PDF', $pdf);

        $this->signIn($this->user)->send('POST', $this->wsUrl($this->ws, "reports/{$id}/download"), ['format' => 'pdf'])->assertOk()->assertJsonStructure(['data' => ['url']]);
    }

    public function test_policy_and_claim_print_to_pdf(): void
    {
        $scope = DB::table('scopes')->where('workspace_id', $this->ws)->where('kind', 'joint')->value('id');
        $policy = DB::table('insurance_policies')->where('workspace_id', $this->ws)->value('id');
        $this->signIn($this->user);
        $claim = $this->send('POST', $this->wsUrl($this->ws, 'r/insurance_claims'), ['scope_id' => $scope, 'policy_id' => $policy, 'loss_date' => now()->toDateString(), 'description' => 'Example loss'])->json('data.id');
        foreach ([['policy', $policy], ['claim', $claim]] as [$s, $id]) {
            $r = $this->get($this->wsUrl($this->ws, "print/{$s}/{$id}"));
            $r->assertOk();
            $this->assertStringStartsWith('%PDF', (string) $r->getContent(), $s);
        }
    }
}
