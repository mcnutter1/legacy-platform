<?php

namespace App\Services\Media;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Decodes an image with GD and re-encodes it as WebP (strips metadata and anything that isn't pixels), sized for its
 * role, then stores it once per workspace. Anything GD can't decode as JPEG/PNG/WebP/GIF is refused. Studio-shot photos
 * are normalised to a uniform framing (see studio()).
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
        $backdrop = null;
        if ($role === 'photo' && ($studio = self::studio($dst, $max))) {
            imagedestroy($dst);
            [$dst, $backdrop] = $studio;
            [$nw, $nh] = [imagesx($dst), imagesy($dst)];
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
            'attribution' => isset($meta['attribution']) ? mb_substr(strip_tags((string) $meta['attribution']), 0, 300) : null, 'backdrop' => $backdrop, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public static function path(object $media): string
    {
        return rtrim((string) config('legacy.media.root'), '/').'/'.$media->storage_path;
    }

    /** Share of the canvas (width, height) a studio subject's bounding box is scaled to fill. */
    private const STUDIO_BOX = [0.86, 0.78];

    /**
     * A studio shot (a car or boat on a plain light or transparent backdrop, as dealers and press kits publish them) is
     * trimmed to its subject and re-centred on a 16:9 canvas of the backdrop colour, scaled to the same box, so a tightly
     * cropped picture and one with wide margins show their subject at the same size. Real-scene photos are left alone.
     *
     * @return array{0: \GdImage, 1: string}|null [canvas, backdrop as #rrggbb]
     */
    private static function studio(\GdImage $im, int $width): ?array
    {
        $bd = self::backdrop($im);
        if (! $bd) {
            return null;
        }
        [$rgb, $cutout] = [array_slice($bd, 0, 3), $bd[3]];
        $w = imagesx($im);
        $h = imagesy($im);
        $step = max(1, intdiv(max($w, $h), 800));
        $fg = function (int $x, int $y) use ($im, $rgb, $cutout): bool {
            $c = imagecolorat($im, $x, $y);
            $alpha = ($c >> 24) & 0x7F;
            if ($cutout) {
                // A cut-out's baked-in shadow is semi-transparent black: only (nearly) opaque pixels are the subject.
                return $alpha < 24;
            }
            if ($alpha >= 96) {
                return false;
            }

            return max(abs((($c >> 16) & 0xFF) - $rgb[0]), abs((($c >> 8) & 0xFF) - $rgb[1]), abs(($c & 0xFF) - $rgb[2])) > 64;
        };
        $rows = [];
        for ($y = 0, $i = 0; $y < $h; $y += $step, $i++) {
            $rows[$i] = 0;
            for ($x = 0; $x < $w; $x += $step) {
                $rows[$i] += $fg($x, $y) ? 1 : 0;
            }
        }
        // The subject is the heaviest band of rows/columns; a separate watermark or stray mark is left out.
        $ry = self::band($rows, (int) ceil(0.03 * count($rows)));
        if (! $ry) {
            return null;
        }
        $cols = [];
        for ($x = 0, $i = 0; $x < $w; $x += $step, $i++) {
            $cols[$i] = 0;
            for ($y = $ry[0] * $step; $y <= min($h - 1, $ry[1] * $step); $y += $step) {
                $cols[$i] += $fg($x, $y) ? 1 : 0;
            }
        }
        $rx = self::band($cols, (int) ceil(0.03 * count($cols)));
        if (! $rx) {
            return null;
        }
        [$x0, $x1, $y0, $y1] = [$rx[0] * $step, min($w - 1, $rx[1] * $step + $step - 1), $ry[0] * $step, min($h - 1, $ry[1] * $step + $step - 1)];
        [$bw, $bh] = [$x1 - $x0 + 1, $y1 - $y0 + 1];
        if ($bw < 16 || $bh < 16) {
            return null;
        }
        $cw = $width;
        $ch = (int) round($width * 9 / 16);
        $scale = min(self::STUDIO_BOX[0] * $cw / $bw, self::STUDIO_BOX[1] * $ch / $bh, 3.0);
        $tw = max(1, (int) round($bw * $scale));
        $th = max(1, (int) round($bh * $scale));
        $out = imagecreatetruecolor($cw, $ch);
        imagefill($out, 0, 0, imagecolorallocate($out, ...$rgb));
        imagealphablending($out, true);
        // Copy everything of the source that lands on the canvas (not just the box), so shadows fade out naturally.
        $ox = ($cw - $tw) / 2 - $x0 * $scale;
        $oy = ($ch - $th) / 2 - $y0 * $scale;
        $sx0 = max(0.0, -$ox / $scale);
        $sy0 = max(0.0, -$oy / $scale);
        $sx1 = min((float) $w, ($cw - $ox) / $scale);
        $sy1 = min((float) $h, ($ch - $oy) / $scale);
        imagecopyresampled($out, $im, (int) round($ox + $sx0 * $scale), (int) round($oy + $sy0 * $scale), (int) $sx0, (int) $sy0,
            (int) round(($sx1 - $sx0) * $scale), (int) round(($sy1 - $sy0) * $scale), (int) round($sx1 - $sx0), (int) round($sy1 - $sy0));

        return [$out, sprintf('#%02x%02x%02x', ...$rgb)];
    }

    /**
     * The backdrop colour when the picture's border is plain: mostly light and near-neutral (or transparent, shown on
     * white) with all four corners backdrop. Null for real scenes.
     *
     * @return array{0: int, 1: int, 2: int, 3: bool}|null [r, g, b, transparent cut-out]
     */
    private static function backdrop(\GdImage $im): ?array
    {
        $w = imagesx($im);
        $h = imagesy($im);
        $classify = function (int $c): ?array {
            if ((($c >> 24) & 0x7F) >= 96) {
                return [];
            }
            [$r, $g, $b] = [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];

            return min($r, $g, $b) >= 215 && max($r, $g, $b) - min($r, $g, $b) <= 24 ? [$r, $g, $b] : null;
        };
        foreach ([[1, 1], [$w - 2, 1], [1, $h - 2], [$w - 2, $h - 2]] as [$x, $y]) {
            if ($classify(imagecolorat($im, max(0, $x), max(0, $y))) === null) {
                return null;
            }
        }
        $pts = [];
        for ($x = 0; $x < $w; $x += max(1, intdiv($w, 160))) {
            $pts[] = [$x, 0];
            $pts[] = [$x, $h - 1];
        }
        for ($y = 0; $y < $h; $y += max(1, intdiv($h, 90))) {
            $pts[] = [0, $y];
            $pts[] = [$w - 1, $y];
        }
        $plain = 0;
        $clear = 0;
        $light = [[], [], []];
        foreach ($pts as [$x, $y]) {
            $k = $classify(imagecolorat($im, $x, $y));
            if ($k !== null) {
                $plain++;
                $clear += $k === [] ? 1 : 0;
                foreach ($k as $ch => $v) {
                    $light[$ch][] = $v;
                }
            }
        }
        if ($plain < 0.7 * count($pts)) {
            return null;
        }
        // Transparent borders (a cut-out) are shown on white.
        if ($clear * 2 >= $plain) {
            return [255, 255, 255, true];
        }
        $median = function (array $xs): int {
            sort($xs);

            return $xs[intdiv(count($xs), 2)];
        };

        return [$median($light[0]), $median($light[1]), $median($light[2]), false];
    }

    /**
     * The longest run of non-empty slots (gaps up to $gap allowed), by total weight.
     *
     * @param  array<int, int>  $counts
     * @return array{0: int, 1: int}|null
     */
    private static function band(array $counts, int $gap): ?array
    {
        [$best, $bestSum, $start, $last, $sum] = [null, 0, null, null, 0];
        foreach ($counts as $i => $n) {
            if ($n < 1) {
                continue;
            }
            if ($start !== null && $i - $last > $gap) {
                if ($sum > $bestSum) {
                    [$best, $bestSum] = [[$start, $last], $sum];
                }
                [$start, $sum] = [null, 0];
            }
            $start ??= $i;
            $sum += $n;
            $last = $i;
        }
        if ($start !== null && $sum > $bestSum) {
            $best = [$start, $last];
        }

        return $best;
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
