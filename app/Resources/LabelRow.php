<?php

namespace App\Resources;

/** Row view for labels: absent (e.g. sensitive, stripped) columns read as null. */
final class LabelRow
{
    public function __construct(private readonly array $a) {}

    public function __get(string $k): mixed
    {
        return $this->a[$k] ?? null;
    }

    public function __isset(string $k): bool
    {
        return isset($this->a[$k]);
    }
}
