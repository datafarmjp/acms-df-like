<?php

declare(strict_types=1);

/** Run on MySQL 8 or MariaDB with utf8mb4_0900_ai_ci support. */
use Acms\Plugins\DF_Like\Tools\LikeCollation;

if (getenv('DF_PLUGIN_TEST_DATABASE')) {
    throw new RuntimeException('This DDL test requires a fresh disposable database.');
}
require dirname(__DIR__, 2) . '/_shared/tests/support/isolated-cms.php';
require dirname(__DIR__) . '/tools/LikeCollation.php';

testCheck($ownsDatabase && $testPdo->query('SELECT DATABASE()')->fetchColumn() === $testDatabase,
    'working exclusively in the fresh test database');
$testPdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
$testPdo->setAttribute(PHP_VERSION_ID >= 80400 ? Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
$prefix = 'fixture_' . bin2hex(random_bytes(4)) . '_';
$base = $prefix . 'df_like';
$tool = new LikeCollation($testPdo, $prefix);

// Separate legacy fixtures. Leave every CMS-cloned table alone.
$definitions = [
    $base => "like_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, like_object_type VARCHAR(32) NOT NULL,
        like_object_id VARCHAR(64) NOT NULL, like_visitor_hash CHAR(64) NOT NULL,
        UNIQUE KEY df_like_target_visitor (like_object_type, like_object_id, like_visitor_hash)",
    $base . '_log' => "log_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, log_object_type VARCHAR(32) NOT NULL,
        log_object_id VARCHAR(64) NOT NULL, log_visitor_hash CHAR(64) NOT NULL, log_referer TEXT",
    $base . '_visitor_state' => 'blog_id INT UNSIGNED NOT NULL, visitor_hash CHAR(64) NOT NULL,
        reason VARCHAR(255), PRIMARY KEY (blog_id, visitor_hash)',
    $base . '_moderation_log' => 'event_id INT UNSIGNED PRIMARY KEY, reason VARCHAR(255)',
    $base . '_moderation_setting' => 'blog_id INT UNSIGNED PRIMARY KEY, article_limit SMALLINT UNSIGNED NOT NULL',
    $base . '_error_log' => 'error_id INT UNSIGNED PRIMARY KEY, error_context MEDIUMTEXT',
];
foreach ($definitions as $name => $columns) {
    $testPdo->exec("CREATE TABLE `$name` ($columns) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci");
}
$testPdo->exec("INSERT INTO `$base` VALUES (1, 'card', '東京', REPEAT('a',64)), (2, 'card', '東京', REPEAT('b',64))");
$testPdo->exec("INSERT INTO `{$base}_log` VALUES (1, 'card', '東京', REPEAT('a',64), NULL)");
$testPdo->exec("INSERT INTO `{$base}_visitor_state` VALUES (1, REPEAT('b',64), NULL), (1, REPEAT('a',64), '保留')");
$testPdo->exec("INSERT INTO `{$base}_moderation_log` VALUES (9, 'test 😀 ')");
$testPdo->exec("INSERT INTO `{$base}_moderation_setting` VALUES (1, 17)");
$testPdo->exec("INSERT INTO `{$base}_error_log` VALUES (3, '日本語テスト 📝')");

// Compare actual bytes and indexes independently of LikeCollation's own inspection.
$snapshot = static function () use ($testPdo, $definitions): array {
    $tables = [];
    foreach ($definitions as $name => $_) {
        $tables[$name] = [
            'schema' => $testPdo->query("SHOW CREATE TABLE `$name`")->fetchColumn(1),
            'rows' => $testPdo->query("SELECT * FROM `$name` ORDER BY 1, 2")->fetchAll(PDO::FETCH_ASSOC),
        ];
    }
    return $tables;
};
$alters = static function () use ($testPdo): int {
    $count = $testPdo->query("SHOW SESSION STATUS LIKE 'Com_alter_table'")->fetchColumn(1);
    if ($count === false) {
        throw new RuntimeException('No ALTER TABLE session counter');
    }
    return (int)$count;
};
$reject = static function (string $database, string $reason) use ($tool, $snapshot, $alters): void {
    $before = $snapshot();
    $count = $alters();
    try {
        $tool->convertCopy($database);
    } catch (RuntimeException $e) {
        if ($e instanceof PDOException || !str_contains($e->getMessage(), $reason)) {
            throw $e;
        }
        testCheck($alters() === $count && $snapshot() === $before, "preflight stopped before DDL: $reason");
        return;
    }
    throw new RuntimeException("Expected preflight rejection: $reason");
};

$count = $alters();
testCheck($tool->plan($tool->inspect()) === array_keys($definitions) && $alters() === $count,
    'diagnosis reports all six tables without alterations');
$reject($testDatabase . '_wrong', '複製DBと接続先');

// A trailing space distinguishes these keys on the source, but not on the target.
$testPdo->exec("INSERT INTO `$base` VALUES (3, 'card', '東京 ', REPEAT('a',64))");
$reject($testDatabase, 'いいねの一意キー');
$testPdo->exec("DELETE FROM `$base` WHERE like_id = 3");

// The third visitor has only a historical row. No unique index catches this alias.
$testPdo->exec("INSERT INTO `{$base}_log` VALUES (2, 'card', '東京 ', REPEAT('c',64), '別の訪問者')");
$reject($testDatabase, 'いいねと履歴の対象ID');
$testPdo->exec("DELETE FROM `{$base}_log` WHERE log_id = 2");

// Deliberately non-hex legacy values distinguish two supplementary characters
// in the source, which the older unicode_ci weights can merge.
$testPdo->exec("INSERT INTO `{$base}_visitor_state` VALUES (2, '😀', NULL), (2, '😁', NULL)");
$reject($testDatabase, '訪問者の主キー');
$testPdo->exec("DELETE FROM `{$base}_visitor_state` WHERE blog_id = 2");

$expected = $snapshot();
foreach ($expected as $name => $table) {
    $expected[$name]['schema'] = str_replace('utf8mb4_0900_ai_ci', 'utf8mb4_unicode_ci', $table['schema']);
}
$count = $alters();
$first = $tool->convertCopy($testDatabase);
testCheck($alters() === $count + 6 && $snapshot() === $expected,
    'conversion changes only collation, preserving data, indexes and numeric-only table');
$count = $alters();
testCheck($tool->plan($first) === [] && $tool->convertCopy($testDatabase) === $first
    && $alters() === $count && $snapshot() === $expected, 'repeat conversion does not run any ALTER TABLE');

// A table default alone cannot prove its existing character columns are portable.
$testPdo->exec("ALTER TABLE `{$base}_moderation_log` MODIFY reason VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
testCheck($tool->plan($tool->inspect()) === [$base . '_moderation_log'], 'detect legacy column under a portable table default');
$count = $alters();
$tool->convertCopy($testDatabase);
testCheck($alters() === $count + 1 && $snapshot() === $expected, 'repair only the table with a legacy column');

// The undo history joins these three text keys. Mixing general_ci and
// unicode_ci can fail even if there are no 0900 tables left to convert.
$historyMatches = static function () use ($testPdo, $base): int {
    return (int)$testPdo->query("SELECT COUNT(*) FROM `$base` c JOIN `{$base}_log` h
        ON c.like_object_type = h.log_object_type AND c.like_object_id = h.log_object_id
        AND c.like_visitor_hash = h.log_visitor_hash")->fetchColumn();
};
testCheck($historyMatches() === 1, 'converted history still matches precisely one current like');
$testPdo->exec("ALTER TABLE `{$base}_log` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
$reject($testDatabase, '照合順序が混在');
foreach (array_keys($definitions) as $name) {
    if ($name !== $base . '_log') {
        $testPdo->exec("ALTER TABLE `$name` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
    }
}
$count = $alters();
$before = $snapshot();
$legacy = $tool->inspect();
testCheck($tool->plan($legacy) === [] && $tool->convertCopy($testDatabase) === $legacy
    && $alters() === $count && $snapshot() === $before && $historyMatches() === 1,
    'consistent general_ci installations remain unchanged and join correctly');
