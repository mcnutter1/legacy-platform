<?php

namespace App\Services\Media;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Decodes an image with GD and re-encodes it as WebP (strips metadata and anything that isn't pixels), sized for its
 * role, then stores it once per workspace. Anything GD can't decode as JPEG/PNG/WebP/GIF is refused.
 */
final class ImageStore
{
    private const MAX_PIXELS = 40_000_000;

    /**
     * @param  array{source: string, source_url?: ?string, page_url?: ?string, license?: ?string, attribution?: ?string}  $meta
     * @return string|null media id
     */
    public static function store(string $workspaceId, string $bytes, string $role, array $meta): ?string
    {
        $info = @getimagesizefromstring($bytes);
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true) || $info[0] * $info[1] > self::MAX_PIXELS) {
            return null;
        }
        [$w, $h] = [$info[0], $info[1]];
        $min = $role === 'logo' ? 32 : 320;
        if ($w < $min || $h < $min / 2) {
            return null;
        }
        $src = @imagecreatefromstring($bytes);
        if (! $src) {
            return null;
        }
        $max = $role === 'logo' ? (int) config('legacy.media.logo_size') : (int) config('legacy.media.photo_width');
        $scale = min(1, $max / max($w, $role === 'logo' ? $h : 1));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 255, 255, 255, $role === 'logo' ? 127 : 0));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($src);
        if ($role === 'logo' && self::blank($dst)) {
            imagedestroy($dst);

            return null;
        }
        ob_start();
        // Logos are flat colour and sharp edges: lossy WebP smears them, so they are stored lossless.
        imagewebp($dst, null, $role === 'logo' ? IMG_WEBP_LOSSLESS : 82);
        $out = (string) ob_get_clean();
        imagedestroy($dst);
        if ($out === '') {
            return null;
        }
        $sha = hash('sha256', $out);
        $existing = DB::table('media')->where('workspace_id', $workspaceId)->where('sha256', $sha)->value('id');
        if ($existing) {
            return $existing;
        }
        $id = (string) Str::ulid();
        $rel = "{$workspaceId}/".substr($sha, 0, 2)."/{$sha}.webp";
        $path = rtrim((string) config('legacy.media.root'), '/').'/'.$rel;
        File::ensureDirectoryExists(dirname($path), 0750);
        file_put_contents($path, $out);
        DB::table('media')->insert(['id' => $id, 'workspace_id' => $workspaceId, 'sha256' => $sha, 'mime' => 'image/webp', 'width' => $nw, 'height' => $nh,
            'bytes' => strlen($out), 'storage_path' => $rel, 'source' => mb_substr($meta['source'], 0, 24), 'source_url' => $meta['source_url'] ?? null,
            'page_url' => $meta['page_url'] ?? null, 'license' => isset($meta['license']) ? mb_substr((string) $meta['license'], 0, 120) : null,
            'attribution' => isset($meta['attribution']) ? mb_substr(strip_tags((string) $meta['attribution']), 0, 300) : null, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public static function path(object $media): string
    {
        return rtrim((string) config('legacy.media.root'), '/').'/'.$media->storage_path;
    }

    /** A "logo" that is a single flat colour (placeholder or generic globe tile) is not worth showing. */
    private static function blank(\GdImage $im): bool
    {
        $w = imagesx($im);
        $h = imagesy($im);
        $seen = [];
        for ($y = 0; $y < $h; $y += max(1, intdiv($h, 12))) {
            for ($x = 0; $x < $w; $x += max(1, intdiv($w, 12))) {
                $seen[imagecolorat($im, $x, $y) & 0x7FF8F8F8] = true;
                if (count($seen) > 1) {
                    return false;
                }
            }
        }

        return true;
    }
}
