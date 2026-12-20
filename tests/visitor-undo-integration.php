<?php

require dirname(__DIR__, 2) . '/_shared/tests/support/isolated-cms.php';

use Acms\Plugins\DF_Like\Services\LikeRepository;
use Acms\Plugins\DF_Like\Services\LikeVisitorUndo;

LikeRepository::ensureTables();
$visitor = hash('sha256', 'test-visitor');
$other = hash('sha256', 'another-visitor');
$start = '2026-11-27T18:00';
$end = '2026-11-27T18:59';
$before = '2026-11-27 17:59:59';
$first = '2026-11-27 18:00:00';
$last = '2026-11-27 18:59:59';
$later = '2026-11-28 09:01:00';

foreach (range(1, 9) as $id) {
    $testPdo->prepare('INSERT INTO acms_entry (entry_id,entry_blog_id,entry_title) VALUES (?,?,?)')
        ->execute([$id, $id === 5 ? 2 : 1, "記事$id"]);
}
$log = static function ($entryId, $action, $at, $hash = null) use ($testPdo, $visitor): void {
    $testPdo->prepare("INSERT INTO acms_df_like_log (
        log_blog_id, log_entry_id, log_object_type, log_object_id, log_action, log_visitor_hash, log_created_at
    ) VALUES (?,?,'entry',?,?,?,?)")->execute([$entryId === 5 ? 2 : 1, $entryId, $entryId, $action, $hash ?? $visitor, $at]);
};
$active = static function ($entryId, $at, $hash = null) use ($testPdo, $visitor): void {
    $testPdo->prepare("INSERT INTO acms_df_like (
        like_blog_id, like_entry_id, like_object_type, like_object_id, like_visitor_hash, like_created_at, like_updated_at
    ) VALUES (?,?,'entry',?,?,?,?)")->execute([$entryId === 5 ? 2 : 1, $entryId, $entryId, $hash ?? $visitor, $at, $at]);
};
$fails = static function (callable $call, string $label): void {
    $failed = false;
    try {
        $call();
    } catch (\Throwable $e) {
        $failed = true;
    }
    testCheck($failed, $label);
};
$preview = static function () use ($visitor, $start, $end): array {
    return LikeVisitorUndo::preview(1, $visitor, $start, $end);
};
$apply = static function ($token, $ids) use ($visitor, $start, $end): array {
    return LikeVisitorUndo::execute(1, $visitor, $start, $end, $token, $ids);
};

$log(1, 'like', $first);
$active(1, $first);
$log(1, 'like', $first, $other);
$active(1, $first, $other);
$log(2, 'like', $first);
$log(2, 'unlike', $first); // Same-second operations are ordered by log_id.
$log(2, 'like', $later);
$active(2, $later);
$log(3, 'like', $first);
$log(3, 'unlike', $later);
$log(4, 'like', $last);
$active(4, $last);
$log(5, 'like', $first);
$active(5, $first);
$log(6, 'like', $before);
$log(6, 'unlike', $first);
$log(6, 'like', $last);
$active(6, $last);
$log(7, 'like', $first); // Incomplete legacy data with no corresponding active row.
$log(8, 'like', $first);
$active(8, $later); // Missing later log: keep the out-of-period row.
$log(9, 'like', $before);
$log(9, 'like', $first); // Duplicate imported history with a supporting older like.
$active(9, $before);

$result = $preview();
testCheck(array_column($result['rows'], 'entry_id') === [1,2,4,6,7,9], 'preview identifies scoped removable articles');
testCheck($result['like_count'] === 6 && $result['active_count'] === 3, 'preview distinguishes current change from historical additions');
testCheck($result['rows'][1]['active_count'] === 0 && $result['rows'][0]['entry_title'] === '記事1', 'preview shows article and protects a later re-like');
$fails(static function () use ($visitor, $end) { LikeVisitorUndo::preview(1, $visitor, '2026-02-31T00:00', $end); }, 'invalid date rejected');
$fails(static function () use ($apply, $result) { $apply($result['token'], [5]); }, 'article outside preview rejected');
$fails(static function () use ($visitor, $start, $result) {
    LikeVisitorUndo::execute(1, $visitor, $start, '2026-11-27T18:58', $result['token'], [1]);
}, 'token bound to the exact period');

$log(1, 'unlike', $last);
$log(1, 'like', $last);
$testPdo->prepare('DELETE FROM acms_df_like WHERE like_entry_id=1 AND like_visitor_hash=?')->execute([$visitor]);
$active(1, $last);
$fails(static function () use ($apply, $result) { $apply($result['token'], [1]); }, 'changed log and current IDs require a fresh preview');
$result = $preview();

$testPdo->exec("CREATE TRIGGER df_test_undo_failure BEFORE DELETE ON acms_df_like_log FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'");
$fails(static function () use ($apply, $result) { $apply($result['token'], [1]); }, 'failed history deletion aborts operation');
$testPdo->exec('DROP TRIGGER df_test_undo_failure');
testCheck($preview() === $result, 'transaction rollback also restores current likes');
$applied = $apply($result['token'], [1,2,6,7,9]);
testCheck($applied === ['removed_likes' => 2, 'removed_logs' => 8], 'execution returns the actual reductions for selected articles');
$fails(static function () use ($apply, $result) { $apply($result['token'], [1,2,6,7,9]); }, 'stale retry cannot undo additional data');
testCheck(array_column($preview()['rows'], 'entry_id') === [4], 'deselected article survives');
testCheck(LikeRepository::count('entry', '1') === 1 && LikeRepository::liked('entry', '1', $other), 'other visitor survives');
testCheck(LikeRepository::liked('entry', '2', $visitor) && LikeRepository::liked('entry', '5', $visitor), 'later re-like and other blog survive');
$all = $testPdo->query('SELECT like_blog_id, like_entry_id, like_visitor_hash FROM acms_df_like ORDER BY like_id')->fetchAll(PDO::FETCH_NUM);
LikeRepository::rebuildCurrentLikesFromLogs(['blog_ids' => [1]]);
testCheck($all === $testPdo->query('SELECT like_blog_id, like_entry_id, like_visitor_hash FROM acms_df_like ORDER BY like_id')->fetchAll(PDO::FETCH_NUM), 'rebuild leaves the resulting state unchanged');
testCheck($testPdo->query("SELECT GROUP_CONCAT(CONCAT(log_action,'@',log_created_at) ORDER BY log_id)
    FROM acms_df_like_log WHERE log_entry_id=3")->fetchColumn() === 'like@' . $first . ',unlike@' . $later, 'a pair crossing the end boundary remains balanced');
testCheck((int)$testPdo->query("SELECT COUNT(*) FROM acms_df_like_log WHERE log_entry_id=2 AND log_created_at<'$later'")->fetchColumn() === 0, 'the old pair contributes nothing to daily or period analytics');

$oldVisitor = hash('sha256', 'object-only-button');
$oldLog = $testPdo->prepare('INSERT INTO acms_df_like_log
    (log_blog_id,log_entry_id,log_object_type,log_object_id,log_action,log_visitor_hash,log_created_at)
    VALUES (1,?,?,?,?,?,?)');
$oldLike = $testPdo->prepare('INSERT INTO acms_df_like
    (like_blog_id,like_entry_id,like_object_type,like_object_id,like_visitor_hash,like_created_at,like_updated_at)
    VALUES (1,?,?,?,?,?,?)');
// Article 1 is a purely legacy like. Article 2 switches between legacy and current
// button formats, including a later re-like after the selected period.
$oldLog->execute([0,'entry','1','like',$oldVisitor,$first]);
$oldLike->execute([0,'entry','1',$oldVisitor,$first,$first]);
$oldLog->execute([0,'entry','2','like',$oldVisitor,$first]);
$oldLog->execute([2,'entry','2','unlike',$oldVisitor,$last]);
$oldLog->execute([2,'entry','2','like',$oldVisitor,$later]);
$oldLike->execute([2,'entry','2',$oldVisitor,$later,$later]);
foreach ([['entry','5'],['entry','500'],['entry','03'],['custom','4']] as [$type, $object]) {
    $oldLog->execute([0,$type,$object,'like',$oldVisitor,$first]);
}
$oldLog->execute([0,'entry','7','like',$oldVisitor,$first]);
$oldLog->execute([8,'entry','7','unlike',$oldVisitor,$last]); // Conflicting explicit owner.
$legacyPreview = LikeVisitorUndo::preview(1, $oldVisitor, $start, $end);
testCheck(array_column($legacyPreview['rows'], 'entry_id') === [1,2] && $legacyPreview['active_count'] === 1,
    'legacy entries resolve only to a verified article in this blog and exclude ambiguous/custom keys');
$applied = LikeVisitorUndo::execute(1, $oldVisitor, $start, $end, $legacyPreview['token'], [1,2]);
testCheck($applied === ['removed_likes' => 1, 'removed_logs' => 3] && LikeRepository::liked('entry', '2', $oldVisitor)
    && !LikeRepository::liked('entry','1',$oldVisitor), 'legacy and current events share one timeline and preserve later re-likes');

// Only change column definitions in our own disposable database.
if ($ownsDatabase) {
    // The valid preview above deliberately left article 4 untouched.
    $confirmed = $preview();
    $current = $testPdo->query("SELECT COLLATION_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'acms_df_like' AND COLUMN_NAME = 'like_object_id'")->fetchColumn();
    $different = $current === 'utf8mb4_unicode_ci' ? 'utf8mb4_general_ci' : 'utf8mb4_unicode_ci';
    $testPdo->exec("ALTER TABLE acms_df_like_log MODIFY log_object_id VARCHAR(64)
        CHARACTER SET utf8mb4 COLLATE $different NOT NULL DEFAULT ''");
    foreach (['preview' => $preview, 'execute' => static function () use ($apply, $confirmed) {
        return $apply($confirmed['token'], [4]);
    }] as $operation => $call) {
        try {
            $call();
            throw new RuntimeException("Unexpected success on mixed collations ($operation)");
        } catch (RuntimeException $e) {
            testCheck(str_starts_with($e->getMessage(), '取り消しを中止しました。いいねと履歴の照合順序'),
                "$operation stops before joining incompatible keys");
        }
    }
    testCheck(LikeRepository::liked('entry', '4', $visitor)
        && (int)$testPdo->query("SELECT COUNT(*) FROM acms_df_like_log WHERE log_entry_id = 4 AND log_visitor_hash = '$visitor'")->fetchColumn() === 1,
        'mixed collations leave both the current like and history intact');
}
