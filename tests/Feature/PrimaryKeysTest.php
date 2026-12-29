<?php

use Illuminate\Support\Facades\Schema;

it('has a primary key on every table', function (): void {
    $missing = collect(Schema::getTableListing(schemaQualified: false))
        ->reject(fn (string $table) => collect(Schema::getIndexes($table))->contains('primary', true))
        ->values();

    expect($missing)->toBeEmpty();
});
