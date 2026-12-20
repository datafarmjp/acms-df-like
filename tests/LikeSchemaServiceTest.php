<?php

/** Capture the SQL sent to the CMS without opening a database connection. */
use Acms\Plugins\DF_Like\Bootstrap;
use Acms\Plugins\DF_Like\Services\LikeErrorLogger;
use Acms\Plugins\DF_Like\Services\LikeRepository;
use Acms\Plugins\DF_Like\Services\LikeSchemaService;

define('DB_PREFIX', 'fixture_');
require_once __DIR__ . '/../Bootstrap.php';
Bootstrap::registerAutoloader();

class DB
{
    public static array $queries = [];

    public static function query(array $query, string $mode)
    {
        self::$queries[] = $query['sql'];
        // Force the missing-table, missing-column and missing-index paths.
        return $mode === 'exec' ? true : ($mode === 'one' ? 0 : []);
    }
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// The logger can run before install/update, including during a failed schema repair.
LikeErrorLogger::ensureTable();
LikeErrorLogger::ensureTable();
check(count(DB::$queries) === 1, 'Lazy error logging must only initialize its own table once');
$errorSql = DB::$queries[0];

$tables = [
    'fixture_df_like', 'fixture_df_like_log', 'fixture_df_like_visitor_state',
    'fixture_df_like_moderation_log', 'fixture_df_like_moderation_setting', 'fixture_df_like_error_log',
];
foreach ([[LikeSchemaService::class, 'ensure'], [LikeRepository::class, 'ensureTables']] as $ensure) {
    DB::$queries = [];
    $ensure();
    $created = [];
    foreach (DB::$queries as $sql) {
        if (preg_match('/^CREATE TABLE IF NOT EXISTS `(\w+)`/', $sql, $match)) {
            $table = $match[1];
            check(!isset($created[$table]), "Repeated creation of $table");
            check(str_ends_with($sql, ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'),
                "Missing portable table options on $table");
            $created[$table] = $sql;
        } else {
            check(!preg_match('/\b(?:COLLATE|CHARSET|CHARACTER\s+SET|CONVERT|DROP|TRUNCATE)\b/i', $sql),
                'Schema repair must not convert existing tables or reset data');
        }
    }
    check(count($created) === count($tables) && !array_diff($tables, array_keys($created)), 'Unexpected table set');
    check($created['fixture_df_like_error_log'] === $errorSql, 'Lazy and normal error table SQL must match');
}

echo "OK: explicit utf8mb4_unicode_ci on six tables, lazy error logging, and non-converting repair.\n";
