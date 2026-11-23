<?php

namespace Tests\Feature;

use App\Services\Auth\StepUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class StepUpSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_step_up_survives_a_concurrent_request_overwriting_the_session(): void
    {
        $session = $this->app['session']->driver();
        $session->start();
        $this->assertFalse(StepUp::isFresh());

        StepUp::markVerified();
        $session->forget('stepup_at');
        $this->assertTrue(StepUp::isFresh(), 'a stale session write must not undo the verification');

        $session->setId(Str::random(40));
        $this->assertFalse(StepUp::isFresh(), 'a new sign-in session needs its own verification');
    }
}
