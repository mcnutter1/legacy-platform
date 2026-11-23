<?php

namespace Tests\Feature;

use App\Services\VaultService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class VaultThumbnailTest extends TestCase
{
    use RefreshDatabase;

    public function test_clean_images_get_an_encrypted_preview_served_with_the_download_rule(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $img = imagecreatetruecolor(1200, 800);
        imagefill($img, 0, 0, imagecolorallocate($img, 30, 90, 60));
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        $doc = $this->signIn($u)->withHeaders(['Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'])
            ->post($this->wsUrl($ws, 'vault/documents'), ['file' => UploadedFile::fake()->createWithContent('example-card.png', $png), 'scope_id' => $joint->id, 'doc_type' => 'id'])
            ->assertCreated()->json('data.document_id');
        $url = $this->wsUrl($ws, "vault/documents/{$doc}/thumbnail");
        $this->signIn($u)->get($url)->assertNotFound();

        $v = DB::table('documents')->where('id', $doc)->value('current_version_id');
        app(VaultService::class)->scan($v);
        $row = DB::table('document_versions')->find($v);
        $this->assertNotNull($row->thumb_path);
        $this->assertStringNotContainsString("\xFF\xD8\xFF", (string) file_get_contents(config('legacy.vault.root').'/'.$row->thumb_path), 'preview is encrypted at rest');

        $res = $this->signIn($u)->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        [$w, $h] = getimagesizefromstring($res->getContent());
        $this->assertSame([600, 400], [$w, $h]);

        $stranger = $this->makeUser('stranger');
        $this->makeWorkspace($stranger);
        $this->signIn($stranger)->get($url)->assertNotFound();
    }
}
