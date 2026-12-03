<?php

namespace App\Services\Assets;

/** Trims and option packages offered for a vehicle or boat make/model/year (what a pricing guide lists). */
interface AssetCatalogSource
{
    public function available(): bool;

    /**
     * @param  array{kind: string, make: string, model: string, year: ?int, trim: ?string}  $q  no identifiers
     * @return array{trims: list<array{name: string, msrp: ?float}>, option_groups: list<array{group: string, options: list<string>}>, note: ?string}
     */
    public function lookup(array $q): array;
}
