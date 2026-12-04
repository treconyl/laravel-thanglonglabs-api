<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Runs one model-written `SELECT` for the admin AI assistant.
 *
 * Two layers: the text checks below reject anything that is not a plain single SELECT calling only
 * allow-listed functions, and on Postgres the statement runs in a READ ONLY transaction with a
 * statement timeout, so writes (`setval`, `nextval`, DML, `SELECT … INTO`, `FOR UPDATE`) fail in the
 * database even if a check is ever bypassed.
 */
final class SafeReadOnlySql
{
    /** Functions the query may call. Everything else (pg_sleep, setval, set_config, dblink…) is refused. */
    private const ALLOWED_FUNCTIONS = [
        'count', 'sum', 'avg', 'min', 'max', 'coalesce', 'nullif', 'greatest', 'least',
        'lower', 'upper', 'trim', 'btrim', 'length', 'char_length', 'substring', 'substr', 'left', 'right',
        'replace', 'concat', 'concat_ws', 'position', 'round', 'abs', 'floor', 'ceil', 'ceiling',
        'date', 'date_trunc', 'date_part', 'extract', 'to_char', 'now', 'age', 'cast', 'varchar', 'numeric', 'decimal',
        'string_agg', 'row_number', 'rank', 'dense_rank',
    ];

    /** SQL keywords that may stand directly before `(` without being a function call. */
    private const KEYWORDS_BEFORE_PAREN = [
        'select', 'from', 'join', 'on', 'using', 'where', 'and', 'or', 'not', 'in', 'exists', 'any', 'all',
        'as', 'over', 'filter', 'having', 'by', 'when', 'then', 'else', 'case', 'is', 'like', 'distinct',
        'union', 'except', 'intersect', 'between',
    ];

    private const STATEMENT_TIMEOUT = '3s';

    /**
     * @return array{sql_executed: string, row_count: int, rows: array<int, object>}|array{error: string, sql_attempted?: string}
     */
    public static function run(string $rawSql): array
    {
        $sql = rtrim(trim($rawSql), "; \t\n\r\0\x0B");

        $error = self::rejectionReason($sql);
        if ($error !== null) {
            return ['error' => $error];
        }

        if (preg_match('/\bLIMIT\s+\d+/i', $sql) !== 1) {
            $sql .= ' LIMIT 25';
        }

        // Always rolled back: nothing to commit, and inside an outer transaction (a savepoint) the
        // rollback also undoes READ ONLY / statement_timeout so they don't leak into the caller.
        DB::beginTransaction();
        try {
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('SET TRANSACTION READ ONLY');
                DB::statement("SET LOCAL statement_timeout = '".self::STATEMENT_TIMEOUT."'");
            }

            $rows = DB::select($sql);
        } catch (Throwable $e) {
            return ['error' => 'Lỗi SQL: '.$e->getMessage(), 'sql_attempted' => $sql];
        } finally {
            DB::rollBack();
        }

        return ['sql_executed' => $sql, 'row_count' => count($rows), 'rows' => array_slice($rows, 0, 30)];
    }

    /**
     * Why the statement is refused, or null when it may run.
     */
    public static function rejectionReason(string $sql): ?string
    {
        if ($sql === '') {
            return 'Câu lệnh SQL trống.';
        }
        if (str_contains($sql, ';')) {
            return 'Chỉ cho phép chạy 1 câu lệnh SELECT duy nhất (không dùng dấu chấm phẩy ;).';
        }
        if (preg_match('/^\s*SELECT\b/i', $sql) !== 1) {
            return 'Chỉ cho phép câu lệnh bắt đầu bằng SELECT (Read-Only 100%).';
        }
        // Backslash (E'' escapes), `$` (dollar quoting) and comments are the ways to make a string
        // literal end somewhere other than where the check below thinks it ends.
        if (preg_match('/[\\\\$]|--|\/\*/', $sql) === 1) {
            return 'Không dùng dấu \\, $ hay chú thích SQL trong truy vấn.';
        }

        $code = preg_replace("/'(?:[^']|'')*'/", "''", $sql);
        if ($code === null || substr_count($code, "'") % 2 !== 0) {
            return 'Chuỗi trong câu lệnh không hợp lệ.';
        }

        if (preg_match('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|CREATE|GRANT|REVOKE|LOCK|UNLOCK|CALL|EXEC|EXECUTE|COPY|INTO|SET|INFORMATION_SCHEMA|PG_\w+)\b/i', $code) === 1) {
            return 'Từ khóa SQL không được phép trong chế độ chỉ đọc an toàn.';
        }
        if (preg_match('/\b(password\w*|remember_token|two_factor_secret|personal_access_tokens|sessions)\b/i', $code) === 1) {
            return 'Không được phép truy vấn các cột/bảng chứa mật khẩu hoặc token xác thực.';
        }
        if (preg_match('/"[^"]*"\s*\(/', $code) === 1) {
            return 'Không được gọi hàm qua tên trong dấu ngoặc kép.';
        }

        preg_match_all('/([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $code, $calls);
        foreach ($calls[1] as $name) {
            $name = strtolower($name);
            if (! in_array($name, self::ALLOWED_FUNCTIONS, true) && ! in_array($name, self::KEYWORDS_BEFORE_PAREN, true)) {
                return "Hàm {$name}() không nằm trong danh sách được phép.";
            }
        }

        return null;
    }
}
