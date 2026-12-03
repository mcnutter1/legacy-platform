<?php

namespace App\Http\Controllers\Api;

use App\Services\Media\ImageStore;
use App\Services\Media\MediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Logos and photos: serve images, choose/replace/hide a record's image, provider keys and background searches. */
class MediaController extends ApiController
{
    private const IMAGE_HEADERS = ['Content-Disposition' => 'inline', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"];

    private function svc(): MediaService
    {
        return new MediaService($this->ctx());
    }

    public function show(string $media): Response
    {
        $m = $this->svc()->readable($media);
        $path = ImageStore::path($m);
        if (! is_file($path)) {
            throw \App\Support\ApiError::notFound();
        }

        return response()->file($path, ['Content-Type' => $m->mime, 'Cache-Control' => 'private, max-age=31536000, immutable', 'ETag' => '"'.$m->sha256.'"'] + self::IMAGE_HEADERS);
    }

    public function streetView(string $property): Response
    {
        $bytes = $this->svc()->streetViewBytes($property) ?? throw \App\Support\ApiError::notFound('No street-level photo.');

        return response($bytes, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400'] + self::IMAGE_HEADERS);
    }

    public function map(string $type): JsonResponse
    {
        return $this->ok((object) $this->svc()->map($type));
    }

    public function detail(string $type, string $id): JsonResponse
    {
        return $this->ok($this->svc()->detail($type, $id));
    }

    public function update(Request $r, string $type, string $id): JsonResponse
    {
        $d = $this->validated($r, ['media_id' => ['nullable', 'string', 'size:26'], 'status' => ['nullable', 'in:auto,none'], 'query' => ['nullable', 'string', 'max:255'], 'domain' => ['nullable', 'string', 'max:255'],
            'search' => ['nullable', 'boolean']]);
        $out = $this->svc()->update($type, $id, array_filter($d, fn ($v, $k) => $k !== 'search' && (array_key_exists($k, $r->all())), ARRAY_FILTER_USE_BOTH));
        if (! empty($d['search']) || array_key_exists('query', $d) || array_key_exists('domain', $d) || ($d['status'] ?? null) === 'auto') {
            $out['job'] = MediaService::queue($this->ctx(), $type, $id, true);
        }

        return $this->ok($out);
    }

    public function link(Request $r, string $type, string $id): JsonResponse
    {
        $d = $this->validated($r, ['url' => ['required', 'url:https', 'max:2000']]);

        return $this->ok($this->svc()->setFromUrl($type, $id, $d['url']));
    }

    public function upload(Request $r, string $type, string $id): JsonResponse
    {
        $r->validate(['file' => ['required', 'file', 'max:20480', 'mimetypes:image/jpeg,image/png,image/webp,image/gif,image/heic,image/heif']]);
        $f = $r->file('file');

        return $this->ok($this->svc()->setFromUpload($type, $id, (string) file_get_contents($f->getRealPath()), (string) $f->getClientOriginalName()));
    }

    public function refresh(Request $r): JsonResponse
    {
        $d = $this->validated($r, ['subject_type' => ['nullable', 'string', 'max:40'], 'subject_id' => ['nullable', 'string', 'size:26']]);
        if (! empty($d['subject_id']) && ! isset(MediaService::SUBJECTS[$d['subject_type'] ?? ''])) {
            throw \App\Support\ApiError::notFound();
        }
        $job = MediaService::queue($this->ctx(), $d['subject_type'] ?? null, $d['subject_id'] ?? null, ! empty($d['subject_id']));

        return $this->ok(['job' => $job, 'queued' => (bool) $job]);
    }

    public function providers(): JsonResponse
    {
        return $this->ok($this->svc()->providers());
    }

    public function saveProvider(Request $r, string $provider): JsonResponse
    {
        $this->privileged();
        $d = $this->validated($r, ['enabled' => ['nullable', 'boolean'], 'publishable' => ['nullable', 'string', 'max:300'], 'secret' => ['nullable', 'string', 'max:300'], 'api_key' => ['nullable', 'string', 'max:300']]);
        $out = $this->svc()->saveProvider($provider, $d);
        MediaService::queue($this->ctx());

        return $this->ok($out);
    }
}
