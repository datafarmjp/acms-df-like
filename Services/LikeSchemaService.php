<?php

namespace Acms\Plugins\DF_Like\Services;

class LikeSchemaService
{
    // Keep fresh tables portable when a MySQL 8 backup is restored on an older server.
    private const TABLE_OPTIONS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public static function isReady(): bool
    {
        $tables = self::tables();
        $required = [
            $tables['likes'] => [
                'like_id', 'like_blog_id', 'like_entry_id', 'like_object_type', 'like_object_id',
                'like_user_id', 'like_visitor_hash', 'like_ip_hash', 'like_user_agent_hash',
                'like_created_at', 'like_updated_at',
            ],
            $tables['logs'] => [
                'log_id', 'log_blog_id', 'log_entry_id', 'log_object_type', 'log_object_id',
                'log_action', 'log_user_id', 'log_visitor_hash', 'log_ip_hash',
                'log_user_agent_hash', 'log_referer', 'log_created_at',
            ],
            $tables['visitors'] => ['blog_id', 'visitor_hash', 'kind', 'reason', 'blocked_until', 'created_at', 'reset_log_id'],
            $tables['events'] => ['event_id', 'blog_id', 'visitor_hash', 'kind', 'reason', 'blocked_until', 'created_at'],
            $tables['settings'] => ['blog_id', 'window_minutes', 'article_limit', 'block_minutes'],
        ];
        $where = [];
        $params = [];
        $expected = 0;
        foreach ($required as $tableIndex => $columns) {
            $tableKey = 'schema_table_' . count($where);
            $columnKeys = [];
            $params[$tableKey] = $tableIndex;
            foreach ($columns as $columnIndex => $column) {
                $columnKey = $tableKey . '_column_' . $columnIndex;
                $columnKeys[] = ':' . $columnKey;
                $params[$columnKey] = $column;
                $expected++;
            }
            $where[] = '(TABLE_NAME = :' . $tableKey . ' AND COLUMN_NAME IN (' . implode(',', $columnKeys) . '))';
        }
        try {
            $count = (int)\DB::query([
                'sql' => 'SELECT COUNT(*) FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE()
                    AND (' . implode(' OR ', $where) . ')',
                'params' => $params,
            ], 'one');
            return $count === $expected;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function ensure(): void
    {
        $tables = self::tables();

        $queries = [
            "CREATE TABLE IF NOT EXISTS `{$tables['likes']}` (
                `like_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `like_blog_id` INT UNSIGNED NOT NULL DEFAULT 0,
                `like_entry_id` INT UNSIGNED NOT NULL DEFAULT 0,
                `like_object_type` VARCHAR(32) NOT NULL DEFAULT 'entry',
                `like_object_id` VARCHAR(64) NOT NULL DEFAULT '',
                `like_user_id` INT UNSIGNED DEFAULT NULL,
                `like_visitor_hash` CHAR(64) NOT NULL,
                `like_ip_hash` CHAR(64) NOT NULL DEFAULT '',
                `like_user_agent_hash` CHAR(64) NOT NULL DEFAULT '',
                `like_created_at` DATETIME NOT NULL,
                `like_updated_at` DATETIME NOT NULL,
                PRIMARY KEY (`like_id`),
                UNIQUE KEY `df_like_target_visitor` (`like_object_type`, `like_object_id`, `like_visitor_hash`),
                KEY `df_like_entry` (`like_blog_id`, `like_entry_id`),
                KEY `df_like_created` (`like_created_at`)
            ) " . self::TABLE_OPTIONS,
            "CREATE TABLE IF NOT EXISTS `{$tables['logs']}` (
                `log_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `log_blog_id` INT UNSIGNED NOT NULL DEFAULT 0,
                `log_entry_id` INT UNSIGNED NOT NULL DEFAULT 0,
                `log_object_type` VARCHAR(32) NOT NULL DEFAULT 'entry',
                `log_object_id` VARCHAR(64) NOT NULL DEFAULT '',
                `log_action` VARCHAR(16) NOT NULL DEFAULT 'like',
                `log_user_id` INT UNSIGNED DEFAULT NULL,
                `log_visitor_hash` CHAR(64) NOT NULL,
                `log_ip_hash` CHAR(64) NOT NULL DEFAULT '',
                `log_user_agent_hash` CHAR(64) NOT NULL DEFAULT '',
                `log_referer` TEXT,
                `log_created_at` DATETIME NOT NULL,
                PRIMARY KEY (`log_id`),
                KEY `df_like_log_target` (`log_object_type`, `log_object_id`, `log_created_at`),
                KEY `df_like_log_visitor_window` (`log_blog_id`, `log_visitor_hash`, `log_action`, `log_created_at`),
                KEY `df_like_log_entry` (`log_blog_id`, `log_entry_id`),
                KEY `df_like_log_action` (`log_action`, `log_created_at`)
            ) " . self::TABLE_OPTIONS,
            "CREATE TABLE IF NOT EXISTS `{$tables['visitors']}` (
                `blog_id` INT UNSIGNED NOT NULL,
                `visitor_hash` CHAR(64) NOT NULL,
                `kind` VARCHAR(12) NOT NULL DEFAULT '',
                `reason` VARCHAR(255) NOT NULL DEFAULT '',
                `blocked_until` DATETIME DEFAULT NULL,
                `created_at` DATETIME DEFAULT NULL,
                `reset_log_id` INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (`blog_id`, `visitor_hash`),
                KEY `df_like_active_blocks` (`blog_id`, `kind`, `blocked_until`)
            ) " . self::TABLE_OPTIONS,
            "CREATE TABLE IF NOT EXISTS `{$tables['events']}` (
                `event_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `blog_id` INT UNSIGNED NOT NULL,
                `visitor_hash` CHAR(64) NOT NULL,
                `kind` VARCHAR(12) NOT NULL,
                `reason` VARCHAR(255) NOT NULL,
                `blocked_until` DATETIME DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`event_id`),
                KEY `df_like_moderation_history` (`blog_id`, `event_id`),
                KEY `df_like_visitor_history` (`blog_id`, `visitor_hash`, `event_id`)
            ) " . self::TABLE_OPTIONS,
            "CREATE TABLE IF NOT EXISTS `{$tables['settings']}` (
                `blog_id` INT UNSIGNED NOT NULL,
                `window_minutes` SMALLINT UNSIGNED NOT NULL,
                `article_limit` SMALLINT UNSIGNED NOT NULL,
                `block_minutes` SMALLINT UNSIGNED NOT NULL,
                PRIMARY KEY (`blog_id`)
            ) " . self::TABLE_OPTIONS,
        ];

        foreach ($queries as $sql) {
            \DB::query(['sql' => $sql, 'params' => []], 'exec');
        }

        self::ensureErrorTable();
        self::repair();
    }

    public static function ensureErrorTable(): void
    {
        $table = self::tables()['errors'];
        \DB::query([
            'sql' => "CREATE TABLE IF NOT EXISTS `{$table}` (
                `error_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `error_type` VARCHAR(32) NOT NULL DEFAULT '',
                `error_blog_id` INT UNSIGNED NOT NULL DEFAULT 0,
                `error_entry_id` INT UNSIGNED NOT NULL DEFAULT 0,
                `error_message` VARCHAR(255) NOT NULL DEFAULT '',
                `error_context` MEDIUMTEXT,
                `error_created_at` DATETIME NOT NULL,
                PRIMARY KEY (`error_id`),
                KEY `df_like_error_created` (`error_created_at`),
                KEY `df_like_error_type` (`error_type`, `error_created_at`),
                KEY `df_like_error_entry` (`error_blog_id`, `error_entry_id`)
            ) " . self::TABLE_OPTIONS,
            'params' => [],
        ], 'exec');
    }

    public static function repair(): void
    {
        $tables = self::tables();
        foreach (self::columns($tables['likes'], $tables['logs']) as $column) {
            self::ensureColumn($column['table'], $column['name'], $column['definition']);
        }

        $visitorIndex = \DB::query([
            'sql' => "SHOW INDEX FROM `{$tables['logs']}` WHERE Key_name = 'df_like_log_visitor_window'",
            'params' => [],
        ], 'all');
        if (!$visitorIndex) {
            self::runRepairSql("ALTER TABLE `{$tables['logs']}` ADD INDEX `df_like_log_visitor_window` (`log_blog_id`, `log_visitor_hash`, `log_action`, `log_created_at`)");
        }
        self::runRepairSql("ALTER TABLE `{$tables['likes']}` MODIFY `like_user_id` INT UNSIGNED DEFAULT NULL");
        self::runRepairSql("ALTER TABLE `{$tables['logs']}` MODIFY `log_user_id` INT UNSIGNED DEFAULT NULL");
    }

    private static function tables(): array
    {
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : (dsn()['prefix'] ?? '');
        return [
            'likes' => $prefix . 'df_like',
            'logs' => $prefix . 'df_like_log',
            'visitors' => $prefix . 'df_like_visitor_state',
            'events' => $prefix . 'df_like_moderation_log',
            'settings' => $prefix . 'df_like_moderation_setting',
            'errors' => $prefix . 'df_like_error_log',
        ];
    }

    private static function columns(string $likes, string $logs): array
    {
        return [
            ['table' => $likes, 'name' => 'like_blog_id', 'definition' => '`like_blog_id` INT UNSIGNED NOT NULL DEFAULT 0'],
            ['table' => $likes, 'name' => 'like_entry_id', 'definition' => '`like_entry_id` INT UNSIGNED NOT NULL DEFAULT 0'],
            ['table' => $likes, 'name' => 'like_object_type', 'definition' => "`like_object_type` VARCHAR(32) NOT NULL DEFAULT 'entry'"],
            ['table' => $likes, 'name' => 'like_object_id', 'definition' => "`like_object_id` VARCHAR(64) NOT NULL DEFAULT ''"],
            ['table' => $likes, 'name' => 'like_user_id', 'definition' => '`like_user_id` INT UNSIGNED DEFAULT NULL'],
            ['table' => $likes, 'name' => 'like_visitor_hash', 'definition' => '`like_visitor_hash` CHAR(64) NOT NULL'],
            ['table' => $likes, 'name' => 'like_ip_hash', 'definition' => "`like_ip_hash` CHAR(64) NOT NULL DEFAULT ''"],
            ['table' => $likes, 'name' => 'like_user_agent_hash', 'definition' => "`like_user_agent_hash` CHAR(64) NOT NULL DEFAULT ''"],
            ['table' => $likes, 'name' => 'like_created_at', 'definition' => '`like_created_at` DATETIME NOT NULL'],
            ['table' => $likes, 'name' => 'like_updated_at', 'definition' => '`like_updated_at` DATETIME NOT NULL'],
            ['table' => $logs, 'name' => 'log_blog_id', 'definition' => '`log_blog_id` INT UNSIGNED NOT NULL DEFAULT 0'],
            ['table' => $logs, 'name' => 'log_entry_id', 'definition' => '`log_entry_id` INT UNSIGNED NOT NULL DEFAULT 0'],
            ['table' => $logs, 'name' => 'log_object_type', 'definition' => "`log_object_type` VARCHAR(32) NOT NULL DEFAULT 'entry'"],
            ['table' => $logs, 'name' => 'log_object_id', 'definition' => "`log_object_id` VARCHAR(64) NOT NULL DEFAULT ''"],
            ['table' => $logs, 'name' => 'log_action', 'definition' => "`log_action` VARCHAR(16) NOT NULL DEFAULT 'like'"],
            ['table' => $logs, 'name' => 'log_user_id', 'definition' => '`log_user_id` INT UNSIGNED DEFAULT NULL'],
            ['table' => $logs, 'name' => 'log_visitor_hash', 'definition' => '`log_visitor_hash` CHAR(64) NOT NULL'],
            ['table' => $logs, 'name' => 'log_ip_hash', 'definition' => "`log_ip_hash` CHAR(64) NOT NULL DEFAULT ''"],
            ['table' => $logs, 'name' => 'log_user_agent_hash', 'definition' => "`log_user_agent_hash` CHAR(64) NOT NULL DEFAULT ''"],
            ['table' => $logs, 'name' => 'log_referer', 'definition' => '`log_referer` TEXT'],
            ['table' => $logs, 'name' => 'log_created_at', 'definition' => '`log_created_at` DATETIME NOT NULL'],
        ];
    }

    private static function ensureColumn(string $table, string $column, string $definition): void
    {
        try {
            $exists = \DB::query([
                'sql' => 'SHOW COLUMNS FROM `' . $table . '` LIKE :column',
                'params' => ['column' => $column],
            ], 'row');
            if ($exists) {
                return;
            }
            self::runRepairSql('ALTER TABLE `' . $table . '` ADD COLUMN ' . $definition);
        } catch (\Throwable $e) {
            LikeErrorLogger::log('schema', $e->getMessage(), [
                'table' => $table,
                'column' => $column,
            ]);
        }
    }

    private static function runRepairSql(string $sql): void
    {
        try {
            $result = \DB::query(['sql' => $sql, 'params' => []], 'exec');
            if ($result === false) {
                LikeErrorLogger::log('schema', self::dbErrorMessage('テーブル補修に失敗しました。'), [
                    'sql' => $sql,
                ]);
            }
        } catch (\Throwable $e) {
            LikeErrorLogger::log('schema', $e->getMessage(), [
                'sql' => $sql,
            ]);
        }
    }

    private static function dbErrorMessage(string $prefix): string
    {
        try {
            $info = \DB::errorInfo();
            $code = (string)\DB::errorCode();
            $parts = [];
            if ($prefix !== '') {
                $parts[] = $prefix;
            }
            if ($code !== '' && $code !== '00000') {
                $parts[] = 'code=' . $code;
            }
            if (is_array($info)) {
                foreach ($info as $part) {
                    $part = trim((string)$part);
                    if ($part !== '' && $part !== '00000') {
                        $parts[] = $part;
                    }
                }
            }
            return implode(' ', array_unique($parts));
        } catch (\Throwable $e) {
            return $prefix;
        }
    }
}
