<?php

namespace Tests\Feature;

use App\Jobs\JobService;
use App\Jobs\RunnerClient;
use App\Services\Assets\AssetCatalogSource;
use App\Services\Assets\BedrockCatalog;
use App\Services\Assets\HinDecoder;
use App\Services\Valuation\AssetValuationService;
use App\Support\AccessContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Vehicle and boat specs: VIN decoding (NHTSA, faked), HIN decoding, AI trims/options catalog (faked), validation. */
class AssetSpecsTest extends TestCase
{
    use RefreshDatabase;

    private const VIN = '5YJSA1E26KF000000';

    public array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['legacy.asset_valuation.ai_enabled' => true]);
        $test = $this;
        $this->app->instance(AssetCatalogSource::class, new class($test) implements AssetCatalogSource
        {
            public function __construct(private readonly AssetSpecsTest $t) {}

            public function available(): bool
            {
                return true;
            }

            public function lookup(array $q): array
            {
                $this->t->asked[] = $q;

                return BedrockCatalog::validate(['trims' => [['name' => 'Long Range', 'msrp' => 79990], ['name' => 'Performance', 'msrp' => 99990], ['name' => '<b>Long Range</b>']],
                    'option_groups' => [['group' => 'Autopilot', 'options' => ['Full Self-Driving Capability', 'Enhanced Autopilot']], ['group' => 'Exterior', 'options' => ['21" Arachnid wheels']], ['group' => 'Empty', 'options' => []]]]);
            }
        });
        Http::fake(['vpic.nhtsa.dot.gov/*' => Http::response(['Results' => [[
            'ErrorCode' => '0', 'Make' => 'TESLA', 'Model' => 'Model S', 'ModelYear' => '2019', 'Trim' => '', 'Series' => 'Long Range', 'BodyClass' => 'Hatchback/Liftback/Notchback',
            'DriveType' => 'AWD/All-Wheel Drive', 'ElectrificationLevel' => 'BEV (Battery Electric Vehicle)', 'FuelTypePrimary' => 'Electric', 'OtherEngineInfo' => 'Dual Motor - Standard',
            'TransmissionStyle' => 'Automatic', 'Doors' => '5', 'Seats' => '5', 'WheelSizeFront' => '19', 'AdaptiveCruiseControl' => 'Standard', 'ParkAssist' => 'Optional',
        ]]])]);
    }

    private function car(): array
    {
        $u = $this->makeUser('owner');
        [$ws, $m, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $car = $this->send('POST', $this->wsUrl($ws, 'r/assets'), ['scope_id' => $joint->id, 'name' => 'Example car', 'kind' => 'vehicle', 'status' => 'owned',
            'serial_number' => self::VIN, 'cost' => '80000'])->assertCreated()->json('data');

        return [$ws, $u, $m, $joint, $car];
    }

    public function test_vin_decodes_into_a_proposal_that_saves_with_the_specs(): void
    {
        [$ws, , , , $car] = $this->car();
        $d = $this->send('POST', $this->wsUrl($ws, "assets/{$car['id']}/decode-vin"))->assertOk()->json('data');
        $this->assertSame(['make' => 'Tesla', 'model' => 'Model S', 'model_year' => 2019], $d['core']);
        $this->assertSame(['Long Range', 'Hatchback', 'AWD', 'Dual Motor - Standard', 'Single-speed (EV)', 'Electric', 5, '19" wheels'],
            [$d['specs']['trim'], $d['specs']['body_style'], $d['specs']['drivetrain'], $d['specs']['engine'], $d['specs']['transmission'], $d['specs']['fuel'], $d['specs']['seats'], $d['specs']['wheels']]);
        $this->assertSame(['Adaptive cruise control'], $d['equipment']);
        Http::assertSent(fn ($r) => str_contains($r->url(), self::VIN) && ! str_contains($r->url(), 'Example'));
        $this->assertNull(DB::table('assets')->where('id', $car['id'])->value('make'), 'decoding saves nothing');

        $v = $this->getJson($this->wsUrl($ws, "assets/{$car['id']}/specs"))->assertOk()->json('data.edit_version');
        $this->withHeaders(['If-Match' => '"'.($v - 1).'"'])->send('PUT', $this->wsUrl($ws, "assets/{$car['id']}/specs"), ['make' => 'Tesla'])->assertStatus(409);
        $saved = $this->withHeaders(['If-Match' => '"'.$v.'"'])->send('PUT', $this->wsUrl($ws, "assets/{$car['id']}/specs"),
            ['make' => 'Tesla', 'model' => 'Model S', 'model_year' => 2019, 'odometer' => 42000, 'specs' => $d['specs'] + ['options' => ['Premium Interior', 'Premium Interior', ''], 'bogus' => 'x']])
            ->assertOk()->json('data');
        $this->assertSame(['Tesla', 42000], [$saved['core']['make'], $saved['core']['odometer']]);
        $this->assertSame(['Premium Interior'], $saved['specs']['options']);
        $this->assertArrayNotHasKey('bogus', $saved['specs']);
        $this->withHeaders(['If-Match' => '"'.$saved['edit_version'].'"'])->send('PUT', $this->wsUrl($ws, "assets/{$car['id']}/specs"), ['specs' => ['drivetrain' => 'Hovercraft']])->assertStatus(422);
    }

    public function test_catalog_job_lists_trims_and_options_and_valuation_sees_the_specs_not_the_vin(): void
    {
        [$ws, $u, $m, , $car] = $this->car();
        $this->send('POST', $this->wsUrl($ws, "assets/{$car['id']}/catalog"))->assertStatus(422);
        $v = $this->getJson($this->wsUrl($ws, "assets/{$car['id']}/specs"))->json('data.edit_version');
        $this->withHeaders(['If-Match' => '"'.$v.'"'])->send('PUT', $this->wsUrl($ws, "assets/{$car['id']}/specs"),
            ['make' => 'Tesla', 'model' => 'Model S', 'model_year' => 2019, 'specs' => ['trim' => 'Long Range', 'options' => ['Full Self-Driving Capability']]])->assertOk();
        $this->send('POST', $this->wsUrl($ws, "assets/{$car['id']}/catalog"))->assertStatus(202);
        $jobs = app(JobService::class);
        while ($job = $jobs->claim('interactive')) {
            $jobs->execute($job, app(RunnerClient::class));
        }
        $this->assertSame([['kind' => 'vehicle', 'make' => 'Tesla', 'model' => 'Model S', 'year' => 2019, 'trim' => 'Long Range']], $this->asked, 'no VIN or name is sent');
        $c = $this->getJson($this->wsUrl($ws, "assets/{$car['id']}/specs"))->json('data.catalog');
        $this->assertSame([['name' => 'Long Range', 'msrp' => 79990], ['name' => 'Performance', 'msrp' => 99990]], $c['trims']);
        $this->assertSame(['Autopilot', 'Exterior'], array_column($c['option_groups'], 'group'));

        $facts = (new AssetValuationService(new AccessContext($u, $ws, $m)))->facts(DB::table('assets')->find($car['id']));
        $this->assertSame(['Long Range', ['Full Self-Driving Capability']], [$facts['Trim'], $facts['options & packages']]);
        $this->assertStringNotContainsString(self::VIN, json_encode($facts));
    }

    public function test_hin_decodes_and_other_kinds_have_no_specs(): void
    {
        $this->assertSame(['mic' => 'ABC', 'serial' => '12345', 'built' => '2024-04', 'model_year' => 2025], HinDecoder::decode('ABC12345D425'));
        $this->assertSame('2025-11', HinDecoder::decode('US-ABC12345K526')['built']);
        $this->assertNull(HinDecoder::decode('not-a-hin'));

        [$ws, , , $joint] = $this->car();
        $boat = $this->send('POST', $this->wsUrl($ws, 'r/assets'), ['scope_id' => $joint->id, 'name' => 'Example boat', 'kind' => 'boat', 'status' => 'owned',
            'serial_number' => 'ABC12345D425'])->assertCreated()->json('data');
        $b = $this->getJson($this->wsUrl($ws, "assets/{$boat['id']}/specs"))->assertOk()->json('data');
        $this->assertSame([2025, null], [$b['hin']['model_year'], $b['vin']]);
        $this->assertContains('hull_type', array_column($b['fields'], 'key'));
        $this->send('POST', $this->wsUrl($ws, "assets/{$boat['id']}/decode-vin"))->assertStatus(422);
        $ring = $this->send('POST', $this->wsUrl($ws, 'r/assets'), ['scope_id' => $joint->id, 'name' => 'Example ring', 'kind' => 'jewelry'])->assertCreated()->json('data');
        $this->getJson($this->wsUrl($ws, "assets/{$ring['id']}/specs"))->assertStatus(422);
    }
}
