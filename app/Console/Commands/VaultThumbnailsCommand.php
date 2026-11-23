<?php

namespace App\Console\Commands;

use App\Services\VaultService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class VaultThumbnailsCommand extends Command
{
    protected $signature = 'legacy:vault-thumbnails {--force : Rebuild existing previews}';

    protected $description = 'Build encrypted card previews for current document versions that are clean and have none';

    public function handle(VaultService $vault): int
    {
        $q = DB::table('document_versions as v')->join('documents as d', 'd.current_version_id', '=', 'v.id')
            ->whereNull('d.archived_at')->whereIn('d.status', ['clean', 'ready'])->where('v.wrapped_key', '!=', '')
            ->when(! $this->option('force'), fn ($q) => $q->whereNull('v.thumb_path'))->select('v.id');
        [$made, $skipped] = [0, 0];
        foreach ($q->cursor() as $v) {
            try {
                $vault->makeThumbnail($v->id) ? $made++ : $skipped++;
            } catch (\Throwable $e) {
                $skipped++;
                $this->warn("{$v->id}: ".mb_substr($e->getMessage(), 0, 120));
            }
        }
        $this->info("Built {$made} preview(s); {$skipped} without a preview (unsupported type or render failure).");

        return self::SUCCESS;
    }
}
