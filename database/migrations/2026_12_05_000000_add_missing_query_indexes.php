<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PostgreSQL does not index foreign keys by itself. These are the ones the app filters / eager loads on.
 */
return new class extends Migration
{
    /** @var array<int, array{string, array<int, string>}> */
    private const INDEXES = [
        ['orders', ['user_id', 'created_at']],
        ['orders', ['delivery_user_id']],
        ['order_items', ['order_id']],
        ['order_items', ['product_id']],
        ['order_status_logs', ['order_id']],
        ['addresses', ['user_id']],
        ['users', ['parent_user_id']],
        ['role_user', ['user_id']],
        ['permission_role', ['role_id']],
        ['order_scan_items', ['order_item_photo_id']],
        ['material_consumptions', ['material_id']],
        ['material_transactions', ['material_id']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as [$table, $columns]) {
            // Skip if a server already carries an index on exactly these columns.
            if (! Schema::hasIndex($table, $columns)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as [$table, $columns]) {
            $name = $table.'_'.implode('_', $columns).'_index';
            if (Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
            }
        }
    }
};
