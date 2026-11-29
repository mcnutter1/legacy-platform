<?php

namespace App\Console\Commands;

use App\Resources\Registry;
use App\Support\Confidential;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SealFieldsCommand extends Command
{
    protected $signature = 'legacy:seal-fields {--dry-run : Count plaintext values without sealing them}';

    protected $description = 'Seal any plaintext values left in confidential columns (idempotent; runs hourly)';

    public function handle(): int
    {
        $total = 0;
        foreach (Registry::CONFIDENTIAL as $type => $cols) {
            $table = Registry::get($type)['table'] ?? $type;
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($cols as $col) {
                // Columns still narrower than text (e.g. indexed) are left clear rather than truncated.
                if (! Schema::hasColumn($table, $col) || ! in_array(strtolower(Schema::getColumnType($table, $col)), ['text', 'mediumtext', 'longtext'], true)) {
                    continue;
                }
                $n = 0;
                DB::table($table)->whereNotNull($col)->where($col, '<>', '')->where($col, 'not like', 'eyJpdiI6%')->orderBy('id')
                    ->select(['id', $col])->chunkById(200, function ($rows) use ($table, $col, &$n) {
                        foreach ($rows as $r) {
                            if (! $this->option('dry-run')) {
                                DB::table($table)->where('id', $r->id)->update([$col => Confidential::seal($r->{$col})]);
                            }
                            $n++;
                        }
                    });
                if ($n) {
                    $this->line(sprintf('%s.%s: %d %s', $table, $col, $n, $this->option('dry-run') ? 'plaintext' : 'sealed'));
                }
                $total += $n;
            }
        }
        $this->info(($this->option('dry-run') ? 'Plaintext values found: ' : 'Sealed: ').$total);

        return self::SUCCESS;
    }
}
