<?php

use App\Support\SafeReadOnlySql;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('refuses anything but one plain SELECT over allow-listed functions', function (string $sql) {
    expect(SafeReadOnlySql::rejectionReason($sql))->toBeString();
})->with([
    'empty' => '',
    'not a select' => 'UPDATE orders SET status = 1',
    'stacked' => 'SELECT 1; DELETE FROM users',
    'pg_sleep' => 'SELECT pg_sleep(5)',
    'quoted function name' => 'SELECT "pg_sleep"(5)',
    'setval' => "SELECT setval('orders_id_seq', 1)",
    'pg_terminate_backend' => 'SELECT pg_terminate_backend(1)',
    'unknown function' => 'SELECT dblink(1)',
    'backslash escape' => "SELECT E'\\'' AS x",
    'dollar quoting' => 'SELECT $$x$$',
    'line comment' => 'SELECT 1 -- x',
    'block comment' => 'SELECT /* x */ 1',
    'unbalanced quote' => "SELECT 'x",
    'select into' => 'SELECT * INTO t FROM orders',
    'for update' => 'SELECT * FROM orders FOR UPDATE',
    'catalog' => 'SELECT * FROM information_schema.tables',
    'password column' => 'SELECT password FROM users',
    'tokens table' => 'SELECT * FROM personal_access_tokens',
]);

it('allows a SELECT with allow-listed functions and keywords before brackets', function (string $sql) {
    expect(SafeReadOnlySql::rejectionReason($sql))->toBeNull();
})->with([
    "SELECT status, count(*) FROM orders WHERE created_at >= date_trunc('month', now()) GROUP BY status",
    "SELECT code FROM orders WHERE status IN ('printed', 'produced') AND EXISTS (SELECT 1 FROM order_items WHERE order_items.order_id = orders.id)",
    "SELECT 'pg_sleep(5) is text here' AS label",
    'SELECT coalesce(sum(total_amount), 0) AS total FROM orders',
]);

it('runs the query, appends a LIMIT and leaves the caller transaction usable', function () {
    DB::table('settings')->insert(['name' => 'Group', 'slug' => 'group-a', 'order' => 0, 'created_at' => now(), 'updated_at' => now()]);

    $result = SafeReadOnlySql::run("SELECT slug FROM settings WHERE slug = 'group-a';");

    expect($result['sql_executed'])->toEndWith(' LIMIT 25')
        ->and($result['row_count'])->toBe(1)
        ->and($result['rows'][0]->slug)->toBe('group-a')
        ->and(DB::table('settings')->where('slug', 'group-a')->exists())->toBeTrue();
});

it('returns the database error instead of throwing', function () {
    expect(SafeReadOnlySql::run('SELECT missing_column FROM settings'))->toHaveKeys(['error', 'sql_attempted']);
});
