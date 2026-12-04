<?php

use App\Services\OrderCodeGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::create(2026, 5, 9, 10, 0, 0));
});

afterEach(function () {
    Carbon::setTestNow();
});

/*
 * Định dạng chốt 09/11/2026 (docblock OrderCodeGenerator): {YY}{MM}{Base36:4}, 8 ký tự
 * viết liền; bộ đếm luỹ kế theo NĂM, sang tháng chỉ đổi prefix. Máy quét ở admin
 * (scan/components/Main.tsx) và API (User OrderController) đều giải mã đúng dạng này.
 */
it('sinh mã đơn 8 ký tự với prefix yymm + base36 counter', function () {
    $code = app(OrderCodeGenerator::class)->generate();

    expect($code)
        ->toMatch('/^2605[0-9A-Z]{4}$/')
        ->toHaveLength(8);
});

it('tăng dần và không trùng khi gọi liên tiếp', function () {
    $generator = app(OrderCodeGenerator::class);
    $codes = [];
    for ($i = 0; $i < 5; $i++) {
        $codes[] = $generator->generate();
    }

    expect($codes)->toEqual([
        '26050001',
        '26050002',
        '26050003',
        '26050004',
        '26050005',
    ]);
});

it('reset counter khi sang năm mới', function () {
    $generator = app(OrderCodeGenerator::class);

    Carbon::setTestNow(Carbon::create(2026, 12, 31, 23, 59, 59));
    $last2026 = $generator->generate();

    Carbon::setTestNow(Carbon::create(2027, 1, 1, 0, 0, 0));
    $first2027 = $generator->generate();

    expect($last2026)->toBe('26120001');
    expect($first2027)->toBe('27010001');
    expect(DB::table('order_year_counters')->count())->toBe(2);
});

it('format counter sang base36 uppercase', function () {
    DB::table('order_year_counters')->insert([
        'year' => 26,
        'last_seq' => 1294,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $code = app(OrderCodeGenerator::class)->generate();

    // 1295 in base36 = "ZZ" → padded "00ZZ"
    expect($code)->toBe('260500ZZ');
});
