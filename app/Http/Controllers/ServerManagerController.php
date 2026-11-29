<?php

namespace App\Http\Controllers;

use App\Services\ServerManager\Helper;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/** Server Manager helper endpoint (manage.mcnutt.cloud/integrate). */
class ServerManagerController extends Controller
{
    public function __invoke(Request $request, Helper $helper): Response
    {
        abort_unless(config('legacy.srvmgr.enabled'), 404);
        $limiter = 'srvmgr:'.$request->ip();
        if (RateLimiter::tooManyAttempts($limiter, 20)) {
            return $this->reply(['error' => 'too many attempts'], false, 429);
        }

        if ($request->isMethod('GET') || $request->has('manager_code')) {
            return $this->pairingPage($request, $helper, $limiter);
        }
        $req = json_decode($request->getContent() ?: '[]', true);
        $req = is_array($req) ? $req : [];
        $action = (string) ($req['action'] ?? '');

        if ($action === 'enroll') {
            [$status, $data] = $helper->enroll($req);
            if ($status !== 200) {
                RateLimiter::hit($limiter, 600);
            }

            return $this->reply($data, $status === 200, $status);
        }
        if (! $helper->authenticate($request)) {
            RateLimiter::hit($limiter, 600);
            Log::notice('srvmgr.unauthorized');

            return response()->json(['ok' => false, 'error' => 'unauthorized'], 401);
        }

        try {
            return match ($action) {
                'health' => $this->reply($helper->health()),
                'stats' => $this->reply($helper->stats()),
                'version' => $this->reply(['version' => (string) config('legacy.release')]),
                'components' => $this->reply(['components' => $helper->components()]),
                'commands' => $this->reply(['commands' => $helper->commands()]),
                'command' => ($out = $helper->command((string) ($req['command'] ?? ''))) === null
                    ? $this->reply(['error' => 'command not declared'], false, 400)
                    : $this->reply(['output' => $out]),
                // Request metadata stays in the Apache log the manager already reads; the app keeps only hashed IPs.
                'logs' => $this->reply(['entries' => []]),
                'maintenance' => $this->reply(['maintenance' => $helper->maintenance(! empty($req['on']))]),
                'migrate' => $this->reply(['error' => 'migrations run only from a deploy'], false, 400),
                default => $this->reply(['error' => 'unknown action'], false, 400),
            };
        } catch (\Throwable $e) {
            Log::warning('srvmgr.action_failed', ['action' => $action, 'error' => class_basename($e)]);

            return $action === 'health'
                ? $this->reply(['status' => 'degraded', 'db' => false, 'time' => now()->toIso8601String()])
                : $this->reply(['error' => 'action failed'], false, 500);
        }
    }

    private function reply(array $data, bool $ok = true, int $status = 200): JsonResponse
    {
        return response()->json($ok ? ['ok' => true, 'data' => $data] : ['ok' => false, 'error' => $data['error'] ?? 'error'], $status)
            ->header('Cache-Control', 'no-store');
    }

    /** Locked until a manager-signed unlock token is pasted; then shows the one-time enrollment payload. */
    private function pairingPage(Request $request, Helper $helper, string $limiter): Response
    {
        abort_if($helper->isPaired(), 404);
        $host = e($request->getHost());
        $body = "<h1>{$host}</h1>";
        $code = $request->input('manager_code');
        if (is_string($code) && $helper->unlock($code)) {
            $payload = e($helper->enrollmentPayload(url('/srvmgr/helper')));
            $body .= '<p>Verified. Copy the enrollment payload into Server Manager (Apps &rarr; Pair app). It is single-use and expires in 15 minutes.</p>'
                ."<textarea readonly rows=\"8\" cols=\"80\">{$payload}</textarea>";
        } else {
            if (is_string($code)) {
                RateLimiter::hit($limiter, 600);
                Audit::log('srvmgr.pairing.rejected');
                $body .= '<p role="alert">Invalid or expired unlock token.</p>';
            }
            $body .= '<p>This app is locked. In Server Manager choose Apps &rarr; Pair app, generate an unlock token and paste it here.</p>'
                .'<form method="post" autocomplete="off"><label for="manager_code">Unlock token</label><br>'
                .'<textarea id="manager_code" name="manager_code" rows="4" cols="80" required></textarea><br><button type="submit">Unlock</button></form>';
        }

        return response("<!doctype html><html lang=\"en\"><meta charset=\"utf-8\"><title>Pair {$host}</title><body>{$body}</body></html>", 200)
            ->header('Content-Type', 'text/html; charset=utf-8')->header('Cache-Control', 'no-store');
    }
}
