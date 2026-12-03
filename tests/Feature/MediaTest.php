<?php

namespace Tests\Feature;

use App\Services\Media\ImageStore;
use App\Services\Media\MediaService;
use App\Services\Media\SafeFetch;
use App\Services\Media\Sources;
use App\Support\AccessContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Logos and photos: safe fetching, re-encoding, automatic lookup, read authorization and key handling. */
class MediaTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/legacy-media-test-'.uniqid();
        config(['legacy.media.root' => $this->root]);
        SafeFetch::$resolver = fn (string $host) => $host === 'intranet.example.com' ? ['10.0.0.5'] : ['93.184.216.34'];
    }

    protected function tearDown(): void
    {
        SafeFetch::$resolver = null;
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private static function png(): string
    {
        $im = imagecreatetruecolor(256, 256);
        imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
        imagefilledellipse($im, 128, 128, 180, 180, imagecolorallocate($im, 20, 90, 160));
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    private function fakeSources(): void
    {
        Http::fake([
            'api.logo.dev/*' => Http::response([['name' => 'Example Bank', 'domain' => 'examplebank.com', 'logo_url' => 'https://img.logo.dev/examplebank.com']]),
            'img.logo.dev/*' => Http::response(self::png(), 200, ['Content-Type' => 'image/png']),
            'www.wikidata.org/*' => Http::response(['search' => []]),
            '*' => Http::response('', 404),
        ]);
    }

    public function test_safe_fetch_refuses_non_https_internal_hosts_and_private_redirects(): void
    {
        Http::fake([
            'cdn.example.com/hop' => Http::response('', 302, ['Location' => 'https://intranet.example.com/secret']),
            '*' => Http::response('ok', 200, ['Content-Type' => 'text/plain']),
        ]);
        $this->assertNull(SafeFetch::get('http://cdn.example.com/a.png'), 'plain http');
        $this->assertNull(SafeFetch::get('https://localhost/a.png'));
        $this->assertNull(SafeFetch::get('https://127.0.0.1/a.png'));
        $this->assertNull(SafeFetch::get('https://169.254.169.254/latest/meta-data'));
        $this->assertNull(SafeFetch::get('https://intranet.example.com/a.png'), 'resolves to a private address');
        $this->assertNull(SafeFetch::get('https://cdn.example.com/hop'), 'redirect to a private address');
        $this->assertSame(200, SafeFetch::get('https://cdn.example.com/ok')['status']);
    }

    public function test_search_hits_must_name_the_same_organisation(): void
    {
        $same = fn (string $q, string $n, ?string $d = null) => Sources::sameName($q, $n, $d);
        $this->assertTrue($same('Example Wholesale Mortgage', 'Example Wholesale Mortgage'));
        $this->assertTrue($same('Example Mutual Insurance', 'Example Mutual Insurance Company'));
        $this->assertTrue($same('Bank Exampl', 'Bank Exampl'));
        $this->assertTrue($same('Example Finance Company, LLC', 'Example Finance Company,'));
        $this->assertTrue($same('Top Line Appliance', 'Topline Appliances'));
        $this->assertTrue($same('Technology Credit Union', 'technologycreditunion', 'technologycreditunion.com'));
        $this->assertTrue($same('Crypto', 'Crypto.com'));
        $this->assertTrue($same('Great Example Insurance Co.', 'Great Example Insurance Group', 'greatexampleinsurancegroup.com'));
        $this->assertTrue($same('Third Example Savings & Loan Association', 'Third Example', 'thirdexample.com'));
        $this->assertFalse($same('Examplco Insurance', 'Examplco', 'examplcosafety.co.za'));
        $this->assertFalse($same('Examplco Insurance', 'EXAMPLCO', 'examplcorealty.com'), 'a shorter name needs its own exact domain');
        $this->assertTrue($same('Examplco Insurance', 'Examplco', 'examplco.com'));
        $this->assertFalse($same('Great Example Insurance', 'Great Example Insurance Group', 'greatexample.co.za'));
        $this->assertTrue($same('Example Technologies', 'Example Technologies Inc', 'example.de'), 'an exact name may be on any domain');
        $this->assertFalse($same('New Jersey Molding', 'New Jersey'), 'a place is not the business');
        $this->assertFalse($same('Examplco Insurance Company of America', 'Insurance Company of America'));
        $this->assertFalse($same('Principal Example Life Insurance Company', 'National Life Insurance Company'));
        $this->assertFalse($same('Smith & Jones', 'Jones'));
        $this->assertFalse($same('Schwabb Retirement - Example', 'Example'));
        $this->assertSame(['Ace Example Insurance', 'Examplecorp'], Sources::variants('Ace Example Insurance / Examplecorp'));
        $this->assertSame('franklintempleton.com', MediaService::fundFamily('Example 529 Plan Franklin Templeton Growth'));
        $this->assertNull(MediaService::fundFamily('Example Arkansas Fund'));
        $this->assertSame(['Example Closets'], Sources::variants('Example Bros, Inc d/b/a Example Closets'));
        $this->assertSame(['Bank Exampl - Personal', 'Bank Exampl'], Sources::variants('Bank Exampl - Personal'));
    }

    public function test_logo_is_found_stored_as_webp_shown_on_rows_and_keys_are_never_returned(): void
    {
        $this->fakeSources();
        $u = $this->makeUser('owner');
        [$ws, $m, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $ctx = new AccessContext($u, $ws, $m);
        $svc = new MediaService($ctx);
        $svc->saveProvider('logo_dev', ['publishable' => 'pk_test_example_key', 'secret' => 'sk_test_example_key']);
        $acct = $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example checking', 'kind' => 'checking', 'institution' => 'Example Bank'])
            ->assertCreated()->json('data.id');

        $pending = $svc->pending('accounts');
        $this->assertCount(1, $pending);
        $this->assertTrue($svc->resolve('accounts', $pending[0][1] ?? DB::table('accounts')->find($acct))['found'], json_encode(DB::table('record_media')->get()).json_encode(Http::recorded()->map(fn ($r) => [$r[0]->url(), $r[1]?->status()])));

        $img = $this->getJson($this->wsUrl($ws, 'r/accounts'))->assertOk()->json('data.0._image');
        $this->assertSame('logo', $img['role']);
        $this->assertSame('logo_dev', $img['source']);
        $media = DB::table('media')->where('workspace_id', $ws->id)->first();
        $this->assertSame('image/webp', $media->mime);
        $this->assertSame(256, (int) $media->width, 'a 256 px logo is kept at full size');
        $this->assertStringContainsString('VP8L', substr((string) file_get_contents($this->root.'/'.$media->storage_path), 12, 4), 'logos are stored lossless');
        $this->assertStringNotContainsString('pk_test', (string) $media->source_url, 'keys are redacted from stored URLs');
        $res = $this->get($this->wsUrl($ws, "media/{$media->id}"))->assertOk();
        $this->assertSame('image/webp', $res->headers->get('Content-Type'));
        $this->assertSame([], $svc->pending('accounts'), 'resolved records are not searched again');

        // An account named only by a nickname is not searched, but a website set by the owner finds its logo.
        $card = $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example Store Card', 'kind' => 'credit_card'])->assertCreated()->json('data.id');
        $this->assertFalse($svc->resolve('accounts', DB::table('accounts')->find($card))['found']);
        $svc->update('accounts', $card, ['domain' => 'examplestore.com']);
        $this->assertTrue($svc->resolve('accounts', DB::table('accounts')->find($card))['found']);

        $providers = $this->getJson($this->wsUrl($ws, 'media/providers'))->assertOk();
        $this->assertStringNotContainsString('pk_test_example_key', $providers->getContent());
        $this->assertStringNotContainsString('sk_test_example_key', $providers->getContent());
        $this->assertTrue($providers->json('data.providers.0.configured'));
        $this->assertStringNotContainsString('sk_test_example_key', (string) DB::table('media_providers')->value('credential_encrypted'));
    }

    public function test_hidden_images_stay_hidden_and_invisible_records_do_not_leak_images(): void
    {
        $this->fakeSources();
        $u = $this->makeUser('owner');
        [$ws, $m, , $private] = $this->makeWorkspace($u);
        $ctx = new AccessContext($u, $ws, $m);
        $svc = new MediaService($ctx);
        $svc->saveProvider('logo_dev', ['publishable' => 'pk_test_example_key', 'secret' => 'sk_test_example_key']);
        $this->signIn($u);
        $acct = $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $private->id, 'name' => 'Example savings', 'kind' => 'savings', 'institution' => 'Example Bank'])
            ->assertCreated()->json('data.id');
        $svc->resolve('accounts', DB::table('accounts')->find($acct));
        $mediaId = DB::table('record_media')->where('subject_id', $acct)->value('media_id');
        $this->assertNotNull($mediaId);

        $other = $this->makeUser('member');
        $this->addMember($ws, $other);
        $this->signIn($other);
        $this->get($this->wsUrl($ws, "media/{$mediaId}"))->assertNotFound();
        $this->assertSame([], $this->getJson($this->wsUrl($ws, 'media/map/accounts'))->assertOk()->json('data'));

        $this->signIn($u);
        $svc->update('accounts', $acct, ['status' => 'none']);
        $svc->resolve('accounts', DB::table('accounts')->find($acct));
        $this->assertNull(DB::table('record_media')->where('subject_id', $acct)->value('media_id'), 'a hidden image is not found again');
        $this->assertNull($this->getJson($this->wsUrl($ws, 'r/accounts'))->json('data.0._image'));
    }

    /** Bounding box of pixels darker than $max on every channel. */
    private static function darkBox(\GdImage $im, int $max = 100): array
    {
        [$x0, $y0, $x1, $y1] = [PHP_INT_MAX, PHP_INT_MAX, -1, -1];
        for ($y = 0; $y < imagesy($im); $y += 2) {
            for ($x = 0; $x < imagesx($im); $x += 2) {
                $c = imagecolorat($im, $x, $y);
                if (max(($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF) <= $max) {
                    [$x0, $y0, $x1, $y1] = [min($x0, $x), min($y0, $y), max($x1, $x), max($y1, $y)];
                }
            }
        }

        return [$x0, $y0, $x1, $y1];
    }

    private function storedImage(string $mediaId): \GdImage
    {
        return imagecreatefromwebp(ImageStore::path(DB::table('media')->find($mediaId)));
    }

    public function test_studio_photos_are_reframed_uniformly_and_real_scenes_are_left_alone(): void
    {
        $u = $this->makeUser('owner');
        [$ws] = $this->makeWorkspace($u);
        $png = function (\GdImage $im): string {
            ob_start();
            imagepng($im);

            return (string) ob_get_clean();
        };

        // Off-centre subject on white, with a far-away watermark that must not count as subject.
        $im = imagecreatetruecolor(1200, 800);
        imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
        imagefilledrectangle($im, 50, 500, 649, 699, imagecolorallocate($im, 20, 20, 20));
        imagefilledrectangle($im, 1150, 780, 1185, 790, imagecolorallocate($im, 40, 40, 40));
        $id = ImageStore::store($ws->id, $png($im), 'photo', ['source' => 'upload']);
        $m = DB::table('media')->find($id);
        $this->assertSame([1600, 900, '#ffffff'], [(int) $m->width, (int) $m->height, $m->backdrop]);
        [$x0, $y0, $x1, $y1] = self::darkBox($this->storedImage($id));
        // 600x200 subject scaled to 86% of the width, centred both ways.
        $this->assertEqualsWithDelta(112, $x0, 6);
        $this->assertEqualsWithDelta(1487, $x1, 6);
        $this->assertEqualsWithDelta(450, ($y0 + $y1) / 2, 6);

        // A cut-out on transparency: the semi-transparent baked-in shadow is not part of the subject.
        $cut = imagecreatetruecolor(1000, 500);
        imagealphablending($cut, false);
        imagesavealpha($cut, true);
        imagefill($cut, 0, 0, imagecolorallocatealpha($cut, 0, 0, 0, 127));
        imagefilledrectangle($cut, 0, 380, 999, 499, imagecolorallocatealpha($cut, 0, 0, 0, 100));
        imagefilledrectangle($cut, 300, 100, 699, 399, imagecolorallocate($cut, 30, 30, 30));
        $id = ImageStore::store($ws->id, $png($cut), 'photo', ['source' => 'upload']);
        $this->assertSame('#ffffff', DB::table('media')->where('id', $id)->value('backdrop'));
        [$x0, $y0, $x1, $y1] = self::darkBox($this->storedImage($id));
        // 400x300 subject: the height (78% of 900) binds, so it is 702 tall and centred.
        $this->assertEqualsWithDelta(702, $y1 - $y0, 8);
        $this->assertEqualsWithDelta(800, ($x0 + $x1) / 2, 6);

        // A real scene (no plain border) keeps its own framing and is shown cropped to fill.
        $scene = imagecreatetruecolor(1200, 800);
        for ($y = 0; $y < 800; $y += 20) {
            imagefilledrectangle($scene, 0, $y, 1199, $y + 19, imagecolorallocate($scene, 40 + $y % 160, 90, 140));
        }
        $id = ImageStore::store($ws->id, $png($scene), 'photo', ['source' => 'upload']);
        $m = DB::table('media')->find($id);
        $this->assertSame([1200, 800, null], [(int) $m->width, (int) $m->height, $m->backdrop]);
    }
}
