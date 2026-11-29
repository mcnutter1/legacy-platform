<?php

namespace Tests\Feature;

use App\Services\Auth\AuthRejected;
use App\Services\Auth\McNuttAuthGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SignInMethodTest extends TestCase
{
    use RefreshDatabase;

    private function gateway(array $requiredAmr): McNuttAuthGateway
    {
        config(['legacy.auth.required_amr' => $requiredAmr]);

        return new McNuttAuthGateway(array_merge(config('legacy.auth'), [
            'app_id' => 'legacy', 'app_secret' => 'test-secret', 'validate_on_callback' => false,
        ]));
    }

    private function signedCallback(array $amr): array
    {
        $json = json_encode(['iss' => 'https://login.mcnutt.cloud', 'iat' => time(), 'exp' => time() + 600, 'session_token' => bin2hex(random_bytes(8)),
            'principal' => ['type' => 'user', 'id' => 'example-uid'], 'identity' => ['uid' => 'example-uid', 'email' => 'pat@example.test'],
            'roles' => ['user'], 'amr' => $amr, 'auth_time' => time()], JSON_UNESCAPED_SLASHES);
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $json, 'test-secret', true)), '+/', '-_'), '=');

        return ['payload' => $json, 'sig' => $sig, 'app_id' => 'legacy'];
    }

    public function test_passkey_sign_in_is_required_when_configured(): void
    {
        $id = $this->gateway(['passkey'])->verifyCallback($this->signedCallback(['pwd', 'totp', 'passkey']));
        $this->assertSame(['pwd', 'totp', 'passkey'], $id->amr);

        try {
            $this->gateway(['passkey'])->verifyCallback($this->signedCallback(['pwd', 'totp']));
            $this->fail('Sign-in without a passkey was accepted.');
        } catch (AuthRejected $e) {
            $this->assertSame('passkey_required', $e->getMessage());
        }

        $this->assertSame(['pwd'], $this->gateway([])->verifyCallback($this->signedCallback(['pwd']))->amr);
    }
}
