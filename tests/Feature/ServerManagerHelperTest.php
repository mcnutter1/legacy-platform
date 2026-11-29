<?php

namespace Tests\Feature;

use App\Services\ServerManager\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServerManagerHelperTest extends TestCase
{
    use RefreshDatabase;

    private string $managerKp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->managerKp = sodium_crypto_sign_keypair();
        config(['legacy.srvmgr.manager_pubkey' => Helper::b64(sodium_crypto_sign_publickey($this->managerKp)),
            'legacy.srvmgr.helper_token' => null, 'legacy.srvmgr.state_path' => sys_get_temp_dir().'/srvmgr-'.bin2hex(random_bytes(4)).'/state.json']);
    }

    private function managerToken(array $claims): string
    {
        $json = json_encode($claims);

        return Helper::b64($json).'.'.Helper::b64(sodium_crypto_sign_detached($json, sodium_crypto_sign_secretkey($this->managerKp)));
    }

    private function signed(string $secret, array $body, ?string $nonce = null, ?int $ts = null)
    {
        $raw = json_encode($body);
        $ts ??= time();
        $nonce ??= bin2hex(random_bytes(16));
        $sig = Helper::b64(hash_hmac('sha256', implode("\n", [$ts, $nonce, 'POST', '/srvmgr/helper', hash('sha256', $raw)]), $secret, true));

        return $this->call('POST', '/srvmgr/helper', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SRVMGR_TIMESTAMP' => (string) $ts,
            'HTTP_X_SRVMGR_NONCE' => $nonce, 'HTTP_X_SRVMGR_SIGNATURE' => 'v1='.$sig, 'HTTP_X_SRVMGR_TOKEN' => $secret], $raw);
    }

    public function test_gated_pairing_then_signed_actions(): void
    {
        $this->get('/srvmgr/helper')->assertOk()->assertSee('This app is locked');
        $this->post('/srvmgr/helper', ['manager_code' => 'not.valid'])->assertSee('Invalid or expired unlock token');
        $forged = Helper::b64(json_encode(['typ' => 'unlock', 'jti' => 'j1', 'exp' => time() + 300])).'.'.Helper::b64(random_bytes(64));
        $this->post('/srvmgr/helper', ['manager_code' => $forged])->assertSee('Invalid or expired unlock token');

        $page = $this->post('/srvmgr/helper', ['manager_code' => $this->managerToken(['typ' => 'unlock', 'jti' => 'j1', 'exp' => time() + 300])])->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<textarea readonly[^>]*>([A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+)</', $page);
        preg_match('/<textarea readonly[^>]*>([A-Za-z0-9_\-.]+)</', $page, $m);
        [$json, $sig] = explode('.', $m[1]);
        $enroll = json_decode(base64_decode(strtr($json, '-_', '+/')), true);
        $this->assertSame(['enroll', 'j1'], [$enroll['typ'], $enroll['jti']]);
        $appPub = base64_decode(strtr($enroll['app_pub'], '-_', '+/'));
        $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode(strtr($sig, '-_', '+/')), base64_decode(strtr($json, '-_', '+/')), $appPub));

        // Knowing the challenge is not enough: the claim must be manager-signed for the same jti + challenge.
        $this->postJson('/srvmgr/helper', ['action' => 'enroll', 'challenge' => $enroll['challenge']])->assertStatus(403);
        $this->postJson('/srvmgr/helper', ['action' => 'enroll', 'challenge' => $enroll['challenge'],
            'claim' => $this->managerToken(['typ' => 'claim', 'jti' => 'other', 'challenge' => $enroll['challenge'], 'exp' => time() + 300])])->assertStatus(403);
        $secret = $this->postJson('/srvmgr/helper', ['action' => 'enroll', 'challenge' => $enroll['challenge'],
            'claim' => $this->managerToken(['typ' => 'claim', 'jti' => 'j1', 'challenge' => $enroll['challenge'], 'exp' => time() + 300])])
            ->assertOk()->json('data.secret');
        $this->assertSame(64, strlen($secret));
        $this->postJson('/srvmgr/helper', ['action' => 'enroll', 'challenge' => $enroll['challenge']])->assertStatus(409);
        $this->get('/srvmgr/helper')->assertNotFound();

        $this->signed($secret, ['action' => 'health'])->assertOk()->assertJsonPath('ok', true)->assertJsonPath('data.db', true);
        $this->signed($secret, ['action' => 'components'])->assertOk()->assertJsonPath('data.components.0.id', 'database');
        $this->signed($secret, ['action' => 'stats'])->assertOk()->assertJsonStructure(['data' => ['users', 'workspaces', 'documents']]);
        $this->signed($secret, ['action' => 'command', 'command' => 'jobs.status'])->assertOk()->assertJsonStructure(['data' => ['output']]);
        $this->signed($secret, ['action' => 'command', 'command' => 'rm -rf'])->assertStatus(400);
        $this->signed($secret, ['action' => 'migrate', 'confirm' => true])->assertStatus(400);
        $this->signed($secret, ['action' => 'nope'])->assertStatus(400)->assertJsonPath('error', 'unknown action');

        // Replay, stale timestamp, wrong secret and the plaintext token header alone are all rejected.
        $this->signed($secret, ['action' => 'health'], 'abcdef0123456789')->assertOk();
        $this->signed($secret, ['action' => 'health'], 'abcdef0123456789')->assertStatus(401);
        $this->signed($secret, ['action' => 'health'], null, time() - 400)->assertStatus(401);
        $this->signed(str_repeat('0', 64), ['action' => 'health'])->assertStatus(401);
        $this->call('POST', '/srvmgr/helper', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SRVMGR_TOKEN' => $secret], '{"action":"health"}')->assertStatus(401);
    }
}
