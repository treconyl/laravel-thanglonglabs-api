<?php

use App\Support\SafeReadOnlySql;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('refuses Postgres functions that sleep, kill or write', function (string $sql) {
    $result = SafeReadOnlySql::run($sql);

    expect($result)->toHaveKey('error')->not->toHaveKey('rows');
})->with([
    'pg_sleep' => 'SELECT pg_sleep(5)',
    'quoted pg_sleep' => 'SELECT "pg_sleep"(5)',
    'schema-qualified sleep' => 'SELECT pg_catalog.pg_sleep(5)',
    'setval' => "SELECT setval('orders_id_seq', 1)",
    'nextval' => "SELECT nextval('orders_id_seq')",
    'terminate backend' => 'SELECT pg_terminate_backend(1)',
    'set_config' => "SELECT set_config('statement_timeout', '0', false)",
    'E-string escape' => "SELECT 1 WHERE 'a' = E'\\'' OR pg_sleep(5) IS NULL",
    'dollar quoting' => 'SELECT $$x$$',
    'stacked statement' => 'SELECT 1; DROP TABLE users',
    'select into' => 'SELECT * INTO orders_copy FROM orders',
    'row lock' => 'SELECT * FROM orders FOR UPDATE',
    'password column' => 'SELECT password FROM users',
]);

it('runs an allowed SELECT and rolls back its read-only settings', function () {
    DB::table('settings')->insert(['name' => 'Group', 'slug' => 'group', 'order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $executed = [];
    DB::listen(function (QueryExecuted $query) use (&$executed): void {
        $executed[] = $query->sql;
    });

    $result = SafeReadOnlySql::run("SELECT count(*) AS total, lower(slug) AS s FROM settings WHERE slug LIKE 'gr%' GROUP BY slug");

    expect($result['row_count'])->toBe(1)
        ->and($result['rows'][0]->total)->toBe(1)
        ->and($executed[0])->toBe('SET TRANSACTION READ ONLY')
        ->and($executed[1])->toStartWith('SET LOCAL statement_timeout');

    // The caller's own transaction is writable again afterwards.
    expect(DB::selectOne('SHOW transaction_read_only')->transaction_read_only)->toBe('off');
    DB::table('settings')->insert(['name' => 'Second', 'slug' => 'second', 'order' => 1, 'created_at' => now(), 'updated_at' => now()]);
    expect(DB::table('settings')->where('slug', 'second')->exists())->toBeTrue();
});

it('cancels a query that runs past the statement timeout', function () {
    DB::table('settings')->insert(collect(range(1, 60))->map(fn (int $i): array => [
        'name' => "G{$i}", 'slug' => "g{$i}", 'order' => $i, 'created_at' => now(), 'updated_at' => now(),
    ])->all());

    $started = microtime(true);
    // 60^6 ≈ 4.7e10 rows: never finishes in 3 s.
    $result = SafeReadOnlySql::run('SELECT count(*) FROM settings a, settings b, settings c, settings d, settings e, settings f');

    expect($result['error'])->toContain('statement timeout')
        ->and(microtime(true) - $started)->toBeLessThan(10);
});
