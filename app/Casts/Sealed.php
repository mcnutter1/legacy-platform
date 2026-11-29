<?php

namespace App\Casts;

use App\Support\Confidential;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;

/** Confidential text column: sealed at rest, plaintext to the application. */
final class Sealed implements CastsAttributes
{
    public function get($model, string $key, mixed $value, array $attributes): ?string
    {
        return Confidential::open($value);
    }

    public function set($model, string $key, mixed $value, array $attributes): ?string
    {
        return Confidential::seal($value);
    }
}
