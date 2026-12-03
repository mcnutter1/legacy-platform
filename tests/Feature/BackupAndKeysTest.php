<?php

namespace Tests\Feature;

use App\Services\Backup\BackupService;
use App\Services\Backup\RestoreService;
use App\Services\VaultService;
use App\Support\AccessContext;
use App\Support\Confidential;
use App\Support\KeyRing;
use App\Support\Kms\LocalKms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

/** KMS key custody, sealed confidential fields, and offsite snapshots with verification, drills and restores. */
class BackupAndKeysTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['legacy.kms.driver' => 'local', 'legacy.kms.local_key' => base64_encode(random_bytes(32)), 'legacy.kms.cache_path' => '',
            'legacy.backup.driver' => 'local', 'legacy.backup.local_path' => $this->vaultRoot.'/offsite', 'legacy.backup.scratch_path' => $this->vaultRoot.'/scratch']);
        KeyRing::useKms(null);
    }

    protected function tearDown(): void
    {
        KeyRing::useKms(null);
        parent::tearDown();
    }

    public function test_keys_live_only_in_the_kms_keyring_and_are_cached_owner_only(): void
    {
        $appKey = config('app.key');
        $vaultKey = config('legacy.vault.root_key');
        $blob = KeyRing::seal(KeyRing::current());
        $this->assertStringNotContainsString(substr($appKey, 7, 20), base64_decode($blob));

        config(['app.key' => '', 'legacy.vault.root_key' => '', 'legacy.kms.secrets' => $blob, 'legacy.kms.cache_path' => $this->vaultRoot.'/run/keyring.json']);
        KeyRing::boot();
        $this->assertSame(['kms', $appKey, $vaultKey], [KeyRing::mode(), config('app.key'), config('legacy.vault.root_key')]);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->vaultRoot.'/run/keyring.json')), -4));
        $this->assertSame('0700', substr(sprintf('%o', fileperms($this->vaultRoot.'/run')), -4));

        // The cache answers without KMS; a different keyring blob ignores it.
        KeyRing::useKms(new LocalKms(random_bytes(32)));
        config(['app.key' => '']);
        KeyRing::boot();
        $this->assertSame($appKey, config('app.key'));
        config(['legacy.kms.secrets' => $blob.'x']);
        $this->expectException(\RuntimeException::class);
        KeyRing::boot();
    }

    public function test_confidential_fields_are_sealed_at_rest_and_plain_in_the_app(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $id = $this->send('POST', $this->wsUrl($ws, 'r/contacts'), ['scope_id' => $joint->id, 'name' => 'Example Attorney', 'kind' => 'attorney',
            'email' => 'counsel@example.test', 'notes' => 'Holds the original will'])->assertCreated()->json('data.id');
        $raw = DB::table('contacts')->find($id);
        $this->assertTrue(Confidential::isSealed($raw->email) && Confidential::isSealed($raw->notes));
        $this->assertSame('Example Attorney', $raw->name, 'names stay queryable');
        $this->assertSame(['counsel@example.test', 'Holds the original will'],
            array_values(array_intersect_key($this->getJson($this->wsUrl($ws, "r/contacts/{$id}"))->json('data'), array_flip(['email', 'notes']))));

        DB::table('contacts')->where('id', $id)->update(['notes' => 'written in the clear by an importer']);
        $this->assertSame('written in the clear by an importer', $this->getJson($this->wsUrl($ws, "r/contacts/{$id}"))->json('data.notes'), 'plaintext still reads');
        $this->artisan('legacy:seal-fields')->assertSuccessful();
        $this->assertTrue(Confidential::isSealed(DB::table('contacts')->where('id', $id)->value('notes')));
        $this->assertSame('written in the clear by an importer', $this->getJson($this->wsUrl($ws, "r/contacts/{$id}"))->json('data.notes'));
    }

    public function test_snapshot_verify_drill_and_element_and_bulk_restores(): void
    {
        $u = $this->makeUser('owner');
        [$ws, $m, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $acct = $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example Checking', 'kind' => 'checking', 'restrictions' => 'Joint signatures'])
            ->assertCreated()->json('data.id');
        $person = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Kid'])->json('data.id');
        $passport = $this->send('POST', $this->wsUrl($ws, 'r/person_documents'), ['scope_id' => $joint->id, 'person_id' => $person, 'kind' => 'passport', 'status' => 'current',
            'expires_on' => '2030-01-01', 'notes' => 'In the safe'])->assertCreated()->json('data.id');
        $doc = $this->withHeaders(['Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'])
            ->post($this->wsUrl($ws, 'vault/documents'), ['file' => UploadedFile::fake()->createWithContent('stmt.txt', 'Example statement text'), 'scope_id' => $joint->id, 'doc_type' => 'other'])
            ->assertCreated()->json('data.document_id');
        $version = DB::table('document_versions')->where('document_id', $doc)->first();
        touch(config('legacy.vault.root').'/'.$version->storage_path, time() - 120);

        $b = new BackupService;
        $run = $b->run('hourly');
        $this->assertSame('ok', $run['status']);
        $this->assertSame(1, $run['vault_new']);
        $this->assertSame(filesize(config('legacy.vault.root').'/'.$version->storage_path), $run['vault_bytes'], 'snapshots record the vault size, not just the database');
        $offsite = config('legacy.backup.local_path');
        $tableFile = $offsite."/snapshots/hourly/{$run['snapshot_id']}/tables/accounts.jsonl.gz.enc";
        $this->assertFileExists($tableFile);
        $this->assertStringNotContainsString('Example Checking', (string) file_get_contents($tableFile), 'table files are encrypted');
        $manifest = json_decode((string) file_get_contents($offsite."/snapshots/hourly/{$run['snapshot_id']}/manifest.json"), true);
        $this->assertSame(1, $manifest['tables']['accounts']['rows']);
        $this->assertSame(0, (new BackupService)->syncVault()['new'], 'vault copies are incremental');

        $v = $b->verify($run['snapshot_id']);
        $this->assertSame('ok', $v['status'], json_encode($v['problems']));
        $this->assertTrue($v['vault_decrypted']);
        $this->assertGreaterThan(0, $v['sealed_checked']);
        $d = $b->drill($run['snapshot_id']);
        $this->assertSame('ok', $d['status'], json_encode($d['problems']));

        // A tampered table file fails verification.
        file_put_contents($tableFile, 'tampered', FILE_APPEND);
        $this->assertSame('failed', (new BackupService)->verify($run['snapshot_id'])['status']);
        $b->run('hourly');
        $snap = DB::table('backup_runs')->orderByDesc('started_at')->value('snapshot_id');

        // Element restore: an edited account goes back; a deleted passport comes back with its record intact.
        $ver = DB::table('accounts')->where('id', $acct)->value('edit_version');
        $this->send('PATCH', $this->wsUrl($ws, "r/accounts/{$acct}"), ['name' => 'Renamed by mistake'], ['If-Match' => '"'.$ver.'"'])->assertOk();
        DB::table('person_documents')->where('id', $passport)->delete();
        $preview = $this->send('POST', $this->wsUrl($ws, 'backups/restore/preview'), ['snapshot_id' => $snap, 'type' => 'accounts', 'id' => $acct])->assertOk()->json('data');
        $this->assertSame(['present', 'Example Checking', 'Renamed by mistake'], [$preview['state'], $preview['snapshot']['name'], $preview['current']['name']]);
        $this->assertContains('name', $preview['changed_fields']);
        $this->send('POST', $this->wsUrl($ws, 'backups/restore'), ['snapshot_id' => $snap, 'type' => 'accounts', 'id' => $acct])->assertOk();
        $this->assertSame('Example Checking', $this->getJson($this->wsUrl($ws, "r/accounts/{$acct}"))->json('data.name'));
        $this->assertSame((int) $ver + 2, (int) DB::table('accounts')->where('id', $acct)->value('edit_version'));
        $this->assertTrue(DB::table('audit_events')->where('action', 'backup.record_restored')->where('subject_id', $acct)->exists());

        $preview = $this->send('POST', $this->wsUrl($ws, 'backups/restore/preview'), ['snapshot_id' => $snap, 'type' => 'persons', 'id' => $person, 'include_children' => true])->json('data');
        $this->assertSame(['in_snapshot' => 1, 'missing_now' => 1], $preview['children']['person_documents']);
        $this->send('POST', $this->wsUrl($ws, 'backups/restore'), ['snapshot_id' => $snap, 'type' => 'persons', 'id' => $person, 'include_children' => true])
            ->assertOk()->assertJsonPath('data.children', 1);
        $this->assertSame('In the safe', $this->getJson($this->wsUrl($ws, "r/person_documents/{$passport}"))->json('data.notes'));

        // Browser: folder tree with statuses, record lists by status, and bulk restore of deleted records.
        DB::table('person_documents')->where('id', $passport)->delete();
        $tree = $this->getJson($this->wsUrl($ws, "backups/snapshots/{$snap}/tree"))->assertOk()->json('data.areas');
        $types = collect($tree)->flatMap(fn ($a) => $a['types'])->keyBy('type');
        $this->assertSame(1, $types['person_documents']['deleted']);
        $this->assertSame(1, $types['accounts']['changed'], 'the earlier restore bumped the version');
        $list = $this->getJson($this->wsUrl($ws, "backups/snapshots/{$snap}/records?type=person_documents&status=deleted"))->assertOk()->json('data');
        $this->assertSame([$passport], array_column($list['records'], 'id'));
        $this->send('POST', $this->wsUrl($ws, 'backups/restore/many'), ['snapshot_id' => $snap, 'type' => 'person_documents', 'ids' => [$passport]])
            ->assertOk()->assertJsonPath('data.restored', 1);
        $this->getJson($this->wsUrl($ws, "backups/snapshots/bogus/tree"))->assertNotFound();

        // Another member without grants can't see or restore anything from snapshots.
        $other = $this->makeUser('member-without-grants');
        $this->addMember($ws, $other);
        $this->signIn($other)->send('POST', $this->wsUrl($ws, 'backups/restore/preview'), ['snapshot_id' => $snap, 'type' => 'accounts', 'id' => $acct])->assertNotFound();

        // Bulk: deleted rows and a lost vault file come back; existing rows are untouched in "missing" mode.
        DB::table('accounts')->where('id', $acct)->delete();
        File::delete(config('legacy.vault.root').'/'.$version->storage_path);
        $res = (new RestoreService(new BackupService))->restoreTables($snap, ['accounts'], null, 'missing', $ws->id);
        $this->assertSame(1, $res['inserted']);
        $this->assertSame(1, (new RestoreService(new BackupService))->restoreVault());
        $this->assertSame('Example statement text', app(VaultService::class)->decrypt($version));
        $this->assertSame('Joint signatures', $this->signIn($u)->getJson($this->wsUrl($ws, "r/accounts/{$acct}"))->json('data.restrictions'));
        $this->getJson($this->wsUrl($ws, 'backups'))->assertOk()->assertJsonPath('data.configured', true)->assertJsonPath('data.latest.snapshot_id', $snap);
    }
}
