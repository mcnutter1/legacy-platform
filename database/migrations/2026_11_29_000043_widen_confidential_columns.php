<?php

use App\Resources\Registry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Confidential columns hold sealed (encrypted) values, which are longer than the plaintext and not JSON: widen them to text. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (Registry::CONFIDENTIAL as $type => $cols) {
            $table = Registry::get($type)['table'] ?? $type;
            if (! Schema::hasTable($table)) {
                continue;
            }
            $indexed = collect(Schema::getIndexes($table))->pluck('columns')->flatten()->all();
            $widen = array_values(array_filter($cols, fn ($c) => Schema::hasColumn($table, $c) && ! in_array($c, $indexed, true)
                && ! in_array(strtolower(Schema::getColumnType($table, $c)), ['text', 'mediumtext', 'longtext'], true)));
            if ($widen) {
                Schema::table($table, function (Blueprint $t) use ($widen) {
                    foreach ($widen as $c) {
                        $t->longText($c)->nullable()->change();
                    }
                });
            }
        }
    }

    public function down(): void {}
};
