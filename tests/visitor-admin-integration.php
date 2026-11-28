<?php
/** Exercise the managed POST wrappers with real CMS blog permissions in a disposable database. */
use Acms\Custom\POST\DFLikeAdminData;
use Acms\Custom\POST\DFLikeVisitorAdmin;
use Acms\Plugins\DF_Like\Services\LikeRepository;
use Acms\Plugins\DF_Like\Services\LikeVisitorModeration;
use Acms\Services\Facades\Common;

foreach (['BID' => 1, 'SUID' => 1, 'SBID' => 1] as $key => $value) {
    define($key, $value);
}
$beforeCmsBoot = static function (PDO $pdo): void {
    $pdo->exec("INSERT INTO acms_blog (blog_id, blog_parent, blog_left, blog_right, blog_status, blog_name, blog_domain)
        VALUES (1,0,1,4,'open','Parent','localhost'),(2,1,2,3,'open','Child','localhost')");
    $pdo->exec("INSERT INTO acms_user (user_id,user_blog_id,user_auth,user_status,user_global_auth)
        VALUES (1,1,'administrator','open','off')");
    $pdo->exec("INSERT INTO acms_entry (entry_id,entry_blog_id,entry_status) VALUES (11,1,'open'),(22,2,'open')");
};
require dirname(__DIR__, 2) . '/_shared/tests/support/isolated-cms.php';
require dirname(__DIR__) . '/template/post/DFLikeVisitorAdmin.php';
require dirname(__DIR__) . '/template/post/DFLikeAdminData.php';

$recorder = new class {
    public $response;
    public function responseJson($payload): void { $this->response = $payload; }
};
Common::swap($recorder);
function visitorPost(array $input, string $class = DFLikeVisitorAdmin::class): array {
    global $recorder;
    $recorder->response = null;
    $post = new $class();
    $post->Post = new Field_Validation();
    foreach ($input as $key => $value) {
        $post->Post->set($key, (string)$value);
    }
    $post->post();
    return $recorder->response;
}

LikeRepository::ensureTables();
testCheck(\Acms\Plugins\DF_Like\Services\LikeBlogContext::entryTarget(0, '22', 1) === [22, '22', 2],
    'an object-only legacy button resolves the owning blog for moderation');
$visitor = str_repeat('a', 64);
$other = str_repeat('a', 10) . str_repeat('b', 54);
foreach ([[1, 11, $visitor], [1, 11, $other], [2, 22, $visitor]] as [$blog, $entry, $hash]) {
    LikeRepository::toggle(['blog_id' => $blog, 'entry_id' => $entry, 'object_type' => 'entry',
        'object_id' => (string)$entry, 'user_id' => null], $hash, hash('sha256', 'ip'), hash('sha256', 'ua'));
}

testCheck(visitorPost(['op' => 'overview'])['data']['settings']['article_limit'] === 5, 'blog opens with default article limit');
testCheck(visitorPost(['op' => 'overview', 'blog_id' => 2])['status'] === 'failure', 'child management requires independent permission');
testCheck(visitorPost(['op' => 'status', 'blog_id' => 2, 'visitor_hash' => $visitor])['status'] === 'failure',
    'quick status checks the same blog permissions as block operations');
$all = visitorPost([], DFLikeAdminData::class);
testCheck($all['status'] === 'success' && $all['data']['history_total'] === 3, 'aggregate analytics still includes descendant history');
foreach ($all['data']['history'] as $row) {
    $manageable = (int)$row['log_blog_id'] === 1;
    testCheck($row['can_manage_visitor'] === $manageable && isset($row['visitor_hash']) === $manageable, 'management controls follow actual blog permission');
    testCheck(array_key_exists('visitor_block', $row) === $manageable && ($row['visitor_block'] ?? null) === null,
        'inactive block state is only exposed for manageable history rows');
}
$filtered = visitorPost(['history_blog_id' => 1, 'history_visitor' => $visitor], DFLikeAdminData::class)['data'];
testCheck($filtered['history_total'] === 1 && $filtered['history'][0]['visitor_hash'] === $visitor
    && $filtered['summary']['active_likes'] === 3, 'exact visitor + blog filter affects only history, including colliding display prefixes');
testCheck(visitorPost(['history_blog_id' => 2, 'history_visitor' => $visitor], DFLikeAdminData::class)['status'] === 'failure', 'scoped filter rejects unauthorized blog');
testCheck(visitorPost(['history_blog_id' => 1, 'history_visitor' => substr($visitor, 0, 10)], DFLikeAdminData::class)['status'] === 'failure', 'display prefix cannot target a visitor');
$target = ['visitor_hash' => $visitor, 'blog_id' => 1];
testCheck(visitorPost($target + ['op' => 'block'])['status'] === 'failure', 'unconfirmed block rejected');
$blocked = visitorPost($target + ['op' => 'block', 'confirm' => 1]);
testCheck($blocked['status'] === 'success' && $blocked['data']['current']['kind'] === 'manual', 'block returns the current state for the popup');
$overview = visitorPost($target + ['op' => 'overview'])['data'];
testCheck($overview['current']['kind'] === 'manual' && count($overview['blocks']) === 1 && count($overview['history']) === 1, 'list, status and history agree');
$manual = ['kind' => 'manual', 'blocked_until' => null];
foreach (visitorPost([], DFLikeAdminData::class)['data']['history'] as $row) {
    $expected = ($row['visitor_hash'] ?? '') === $visitor ? $manual : null;
    testCheck(($row['visitor_block'] ?? null) === $expected, 'manual block status is scoped to the exact visitor and authorized blog');
}
$public = LikeRepository::adminData(10, LikeRepository::filtersFromInput('', '', 'current', 1));
foreach ($public['history'] as $row) {
    testCheck(!isset($row['visitor_hash']) && !isset($row['can_manage_visitor']) && !array_key_exists('visitor_block', $row)
        && !array_key_exists('log_visitor_hash', $row), 'public analytics returns only display ID even for blocked visitors');
}
$unblocked = visitorPost($target + ['op' => 'unblock', 'confirm' => 1]);
testCheck($unblocked['status'] === 'success' && $unblocked['data'] === ['current' => null]
    && LikeVisitorModeration::status(1, $visitor) === null, 'manual unblock takes effect and returns unblocked state');
$historyInput = ['history_blog_id' => 1, 'history_visitor' => $visitor];
testCheck(visitorPost($historyInput, DFLikeAdminData::class)['data']['history'][0]['visitor_block'] === null,
    'admin like history refresh immediately clears an unblocked visitor');

$expiry = date('Y-m-d H:i:s', time() + 300);
$setPause = $testPdo->prepare("UPDATE acms_df_like_visitor_state SET kind = 'auto', blocked_until = ? WHERE blog_id = ? AND visitor_hash = ?");
$setPause->execute([$expiry, 1, $visitor]);
LikeVisitorModeration::setManual(2, $visitor, true);
$temporary = ['kind' => 'auto', 'blocked_until' => $expiry];
$scopedBlocks = LikeVisitorModeration::activeForVisitors([1 => [$visitor => $visitor], 2 => [$visitor => $visitor]]);
testCheck($scopedBlocks[1][$visitor] === $temporary && $scopedBlocks[2][$visitor] === $manual,
    'the same visitor can have different current block states by blog');
testCheck(visitorPost($historyInput, DFLikeAdminData::class)['data']['history'][0]['visitor_block'] === $temporary,
    'admin like history includes the automatic pause deadline');
$quickState = visitorPost($target + ['op' => 'status'])['data']['current'];
testCheck($quickState['kind'] === 'auto' && $quickState['blocked_until'] === $expiry, 'quick status includes active pause deadline');
$setPause->execute([date('Y-m-d H:i:s', time() - 1), 1, $visitor]);
testCheck(visitorPost($historyInput, DFLikeAdminData::class)['data']['history'][0]['visitor_block'] === null,
    'expired automatic pauses no longer appear in admin like history');
testCheck(visitorPost($target + ['op' => 'status'])['data'] === ['current' => null], 'quick status excludes expired pauses');

testCheck(visitorPost(['op' => 'save_settings', 'window_minutes' => 15, 'article_limit' => 7, 'block_minutes' => 90])['data']['article_limit'] === 7
    && LikeVisitorModeration::settings(2)['article_limit'] === 5, 'settings apply only to their blog');
$period = $target + ['start_at' => date('Y-m-d') . 'T00:00', 'end_at' => date('Y-m-d') . 'T23:59'];
$preview = visitorPost($period + ['op' => 'preview_undo'])['data'];
testCheck($preview['active_count'] === 1 && count($preview['rows']) === 1, 'preview resolves exact visitor and counts current likes');
$result = visitorPost($period + ['op' => 'undo', 'confirm' => 1, 'token' => $preview['token'], 'entry_ids' => '[11]']);
testCheck($result['status'] === 'success' && $result['data']['removed_likes'] === 1
    && LikeRepository::count('entry', '11') === 1 && LikeRepository::count('entry', '22') === 1, 'undo keeps the other visitor and child blog intact');
testCheck(visitorPost($target + ['op' => 'block', 'confirm' => 1])['status'] === 'success', 'visitor can be blocked after all their likes were undone');
testCheck(visitorPost(['op' => 'unblock', 'visitor_hash' => str_repeat('1', 64), 'confirm' => 1])['status'] === 'failure',
    'block operations do not create unknown visitors');
