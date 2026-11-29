<?php

namespace App\Casts;

use App\Support\Confidential;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;

/** Confidential JSON column: sealed at rest, an array to the application. */
final class SealedJson implements CastsAttributes
{
    public function get($model, string $key, mixed $value, array $attributes): mixed
    {
        return Confidential::openJson($value);
    }

    public function set($model, string $key, mixed $value, array $attributes): ?string
    {
        return Confidential::sealJson($value);
    }
}
