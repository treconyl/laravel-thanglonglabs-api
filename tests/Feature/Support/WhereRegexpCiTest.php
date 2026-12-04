<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('filters case-insensitively with whereRegexpCi, NULLs never matching', function () {
    foreach (['AB12-3T', 'b20', 'T5x', 'Khung', null] as $value) {
        DB::table('settings')->insert(['name' => 'regexp-fixture', 'slug' => uniqid('s'), 'description' => $value, 'order' => 0]);
    }

    $match = fn (string $re, bool $not = false): array => DB::table('settings')->where('name', 'regexp-fixture')
        ->whereRegexpCi('description', $re, $not)->orderBy('id')->pluck('description')->all();

    expect($match('^(b|ab)[0-9]'))->toBe(['AB12-3T', 'b20'])
        ->and($match('^(t[0-9]|bk)', true))->toBe(['AB12-3T', 'b20', 'Khung']);
});
