<?php

require dirname(__DIR__, 2) . '/_shared/tests/support/isolated-cms.php';

use Acms\Plugins\DF_Like\Services\LikeRepository;
use Acms\Plugins\DF_Like\Services\LikeVisitorUndo;

if (($argv[1] ?? '') === 'rebuild') {
    DB::query(['sql' => 'SET @df_test_race_rebuild=1', 'params' => []], 'exec');
    $result = LikeRepository::rebuildCurrentLikesFromLogs(['blog_ids' => [1]]);
    testCheck($result['skipped'] === 1 && !$result['failed'] && !$result['created'], 'rebuild skips a target cancelled after its initial read');
    exit;
}

LikeRepository::ensureTables();
$testPdo->exec("INSERT INTO acms_entry (entry_id,entry_blog_id,entry_title) VALUES (1,1,'競合テスト')");
$visitor = hash('sha256', 'rebuild-race');
$testPdo->prepare("INSERT INTO acms_df_like_log (
    log_blog_id, log_entry_id, log_object_id, log_visitor_hash, log_created_at
) VALUES (1,1,'1',?,'2026-11-27 18:00:00')")->execute([$visitor]);
$testPdo->prepare("INSERT INTO acms_df_like (
    like_blog_id, like_entry_id, like_object_id, like_visitor_hash, like_created_at, like_updated_at
) VALUES (1,1,'1',?,'2026-11-27 18:00:00','2026-11-27 18:00:00')")->execute([$visitor]);

$start = '2026-11-27T17:00';
$end = '2026-11-27T19:00';
$preview = LikeVisitorUndo::preview(1, $visitor, $start, $end);
$gate = $testPdo->quote($testDatabase . '-gate');
$marker = $testPdo->quote($testDatabase . '-rebuild');
$testPdo->query("SELECT GET_LOCK($gate, 5)")->fetchAll();
// Only the second CMS connection stops here, after reading the candidates but
// before locking this visitor. The primary connection performs the real undo.
$testPdo->exec("CREATE TRIGGER df_test_gate BEFORE INSERT ON acms_df_like_visitor_state
    FOR EACH ROW BEGIN
        IF @df_test_race_rebuild = 1 THEN
            SET @df_test_mark = GET_LOCK($marker,0);
            SET @df_test_wait = GET_LOCK($gate,15);
            SET @df_test_release = RELEASE_LOCK($gate);
        END IF;
    END");
$process = proc_open([PHP_BINARY, __FILE__, 'rebuild'], [
    0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1],
], $pipes, null, array_merge(getenv(), ['DF_PLUGIN_TEST_DATABASE' => $testDatabase]));
if (!is_resource($process)) {
    throw new RuntimeException('Failed to start the second CMS connection.');
}
fclose($pipes[0]);
try {
    $deadline = microtime(true) + 10;
    while (!$testPdo->query("SELECT IS_USED_LOCK($marker)")->fetchColumn()) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Rebuild did not reach the test gate.');
        }
        usleep(10000);
    }
    $undone = LikeVisitorUndo::execute(1, $visitor, $start, $end, $preview['token'], [1]);
    testCheck($undone['removed_likes'] === 1, 'undo commits while rebuild has already listed the candidate');
} finally {
    $testPdo->query("SELECT RELEASE_LOCK($gate)")->fetchAll();
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    echo $output;
}
testCheck($status === 0 && LikeRepository::count('entry', '1') === 0, 'overlapping rebuild does not resurrect the cancelled like');
$testPdo->exec("INSERT INTO acms_df_like_log (log_blog_id, log_entry_id, log_object_id, log_visitor_hash, log_created_at)
    VALUES (0,1,'legacy','old-key','2026-11-27 18:00:00')");
$legacy = LikeRepository::rebuildCurrentLikesFromLogs([]);
testCheck($legacy['created'] === 1 && $legacy['failed'] === 0, 'legacy blog 0 and noncanonical visitor keys are still rebuilt');
$testPdo->prepare("INSERT INTO acms_df_like (like_blog_id,like_entry_id,like_object_id,like_visitor_hash,like_created_at,like_updated_at)
    VALUES (1,1,'1',?,'2026-11-27 18:00:00','2026-11-27 18:00:00')")->execute([$visitor]);
$testPdo->prepare("INSERT INTO acms_df_like_log (log_blog_id,log_entry_id,log_object_id,log_visitor_hash,log_action,log_created_at)
    VALUES (1,1,'1',?,'unlike','2026-11-27 19:00:00')")->execute([$visitor]);
$unliked = LikeRepository::rebuildCurrentLikesFromLogs(['blog_ids' => [1]]);
testCheck($unliked['deleted'] === 1 && !$unliked['failed'] && !LikeRepository::count('entry', '1'), 'a latest unlike still removes stale current likes inside the selected blog');
