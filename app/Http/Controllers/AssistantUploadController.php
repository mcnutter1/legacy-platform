<?php

namespace App\Http\Controllers;

use App\Services\Mcp\AssistantUploads;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** PUT /upload/{token}: raw file bytes (or multipart `file`) from a connected assistant's sandbox. */
class AssistantUploadController extends Controller
{
    public function __invoke(Request $r, string $token): JsonResponse
    {
        $key = 'assistant-upload:'.$r->ip();
        if (RateLimiter::tooManyAttempts($key, 30)) {
            return response()->json(['ok' => false, 'error' => 'rate_limited', 'message' => 'Too many uploads. Try again in a few minutes.'], 429);
        }
        RateLimiter::hit($key, 600);
        if ((int) $r->header('Content-Length', '0') > AssistantUploads::MAX_BYTES + 1024 * 1024) {
            return response()->json(['ok' => false, 'error' => 'size', 'message' => 'The file must be 10 MB or less.'], 413);
        }
        $file = $r->file('file');
        $bytes = $file ? (string) file_get_contents($file->getRealPath()) : $r->getContent();
        [$status, $body] = AssistantUploads::receive($token, $bytes, $r->header('X-Content-SHA256'));

        return response()->json($body, $status)->header('Cache-Control', 'no-store');
    }
}
