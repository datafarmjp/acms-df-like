<?php

namespace Acms\Plugins\DF_Like\Services {
    // Replay the incident using the same local clock as the like/history writers.
    function date($format, $timestamp = null) {
        return \date($format, $timestamp ?? $GLOBALS['moderationFixtureClock'] ?? time());
    }
}

namespace {
    use Acms\Plugins\DF_Like\Services\LikeRepository;
    use Acms\Plugins\DF_Like\Services\LikeVisitorModeration as Moderation;

    require dirname(__DIR__, 2) . '/_shared/tests/support/isolated-cms.php';

    function fixtureTime(string $time): void
    {
        $date = '2026-11-27 ' . $time;
        $GLOBALS['moderationFixtureClock'] = strtotime($date);
        DB::query(['sql' => 'SET timestamp = UNIX_TIMESTAMP(:date)', 'params' => ['date' => $date]], 'exec');
    }
    function vote(int $id, string $visitor = 'visitor-a', int $blog = 1): array
    {
        return LikeRepository::toggle([
            'blog_id' => $blog, 'entry_id' => $id, 'object_type' => 'entry', 'object_id' => (string)$id, 'user_id' => null,
        ], hash('sha256', $visitor), hash('sha256', 'ip-' . $visitor), hash('sha256', 'ua'));
    }

    if (($argv[1] ?? '') === 'race') {
        fixtureTime('21:01:00');
        echo "ready\n";
        fgets(STDIN);
        echo vote((int)$argv[2], 'parallel')['action'] . "\n";
        exit;
    }

    $hash = hash('sha256', 'visitor-a');
    testCheck(Moderation::settings(1) === ['window_minutes' => 10, 'article_limit' => 5, 'block_minutes' => 60], 'upgrade gets the 10/5/60 default');
    foreach (['17:58:09' => 4732, '17:58:46' => 4722, '17:59:15' => 4721, '18:00:02' => 4714, '18:01:32' => 4691] as $at => $id) {
        fixtureTime($at);
        testCheck(vote($id)['action'] === 'like', "accepted article at $at");
    }
    fixtureTime('18:02:37');
    testCheck(vote(4683)['action'] === 'blocked', 'sixth article blocked at 18:02:37');
    $auto = Moderation::status(1, $hash);
    testCheck($auto['kind'] === 'auto' && $auto['blocked_until'] === '2026-11-27 19:02:37' && str_contains($auto['reason'], '6記事目'), 'exact pause reason and deadline');
    testCheck(vote(4732)['action'] === 'unlike', 'can withdraw an existing like during a pause');
    testCheck(vote(9001, 'visitor-b')['action'] === 'like', 'other visitor in same blog unaffected');
    testCheck(vote(9002, 'visitor-a', 2)['action'] === 'like', 'same visitor in different blog unaffected');
    fixtureTime('18:47:24');
    testCheck(vote(4569)['action'] === 'blocked', 'later burst at 18:47 still paused');
    fixtureTime('18:48:33');
    testCheck(vote(4638)['action'] === 'blocked' && count(Moderation::history(1, $hash)) === 1, 'rejected attempts do not duplicate history or extend pause');
    testCheck(!LikeRepository::liked('entry', '4683', $hash), 'rejected article has no current like');
    fixtureTime('19:02:36');
    testCheck(count(Moderation::activeBlocks(1)) === 1, 'visible immediately before expiry');
    fixtureTime('19:02:37');
    testCheck(Moderation::activeBlocks(1) === [] && vote(4638)['action'] === 'like', 'unblocked at exact expiry');

    $settings = ['window_minutes' => 20, 'article_limit' => 1, 'block_minutes' => 5];
    Moderation::saveSettings(2, $settings);
    testCheck(Moderation::settings(2) === $settings && Moderation::settings(1)['article_limit'] === 5, 'settings isolated by blog');
    try {
        Moderation::saveSettings(2, ['window_minutes' => 0] + $settings);
        throw new \RuntimeException('invalid setting accepted');
    } catch (\InvalidArgumentException $e) {
        testCheck(Moderation::settings(2) === $settings, 'reject invalid setting without partial save');
    }
    fixtureTime('19:10:00');
    testCheck(vote(9101, 'visitor-a', 2)['action'] === 'like', 'configured first article');
    fixtureTime('19:10:10');
    testCheck(vote(9101, 'visitor-a', 2)['action'] === 'unlike', 'withdraw in configured window');
    fixtureTime('19:10:20');
    testCheck(vote(9101, 'visitor-a', 2)['action'] === 'like', 'same article counts once');
    fixtureTime('19:11:00');
    testCheck(vote(9102, 'visitor-a', 2)['action'] === 'blocked', 'second distinct article stops this blog');
    Moderation::setManual(2, $hash, true);
    Moderation::setManual(2, $hash, true);
    fixtureTime('19:17:00');
    testCheck(Moderation::status(2, $hash)['kind'] === 'manual' && vote(9102, 'visitor-a', 2)['action'] === 'blocked', 'manual override outlives original automatic deadline');
    Moderation::setManual(2, $hash, false);
    Moderation::setManual(2, $hash, false);
    testCheck(array_column(Moderation::history(2, $hash), 'kind') === ['unblock', 'manual', 'auto'], 'manual operations are idempotent and auditable');
    testCheck(vote(9102, 'visitor-a', 2)['action'] === 'like', 'manual release immediately permits new likes in old window');
    testCheck(vote(9103, 'visitor-a', 2)['action'] === 'blocked', 'new window starts at manual release, including same-second likes');
    fixtureTime('19:22:00');
    testCheck(vote(9103, 'visitor-a', 2)['action'] === 'like', 'short pause expires before configured window');

    // A failed audit write must also undo the state change.
    $testPdo->exec("CREATE TRIGGER fixture_moderation_fail BEFORE INSERT ON acms_df_like_moderation_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'");
    try {
        Moderation::setManual(1, $hash, true);
        throw new \LogicException('failed audit write allowed');
    } catch (\RuntimeException $e) {
        testCheck(Moderation::status(1, $hash) === null && count(Moderation::history(1, $hash)) === 1, 'audit failure rolls back state');
    } finally {
        $testPdo->exec('DROP TRIGGER fixture_moderation_fail');
    }
    // Pre-update visitors already have like logs, even though no state row exists yet.
    $legacyHash = hash('sha256', 'pre-update');
    $insert = $testPdo->prepare("INSERT INTO acms_df_like_log (log_blog_id, log_entry_id, log_object_type, log_object_id, log_action, log_visitor_hash, log_created_at)
        VALUES (1, ?, 'entry', ?, 'like', ?, '2026-11-27 20:00:00')");
    for ($id = 9301; $id <= 9305; $id++) {
        $insert->execute([$id, (string)$id, $legacyHash]);
    }
    fixtureTime('20:10:00');
    testCheck(vote(9306, 'pre-update')['action'] === 'blocked', 'pre-update history at the inclusive ten-minute boundary counts');

    // Two independent CMS sessions race for the fifth slot at the same instant.
    fixtureTime('21:00:00');
    for ($id = 9201; $id <= 9204; $id++) {
        vote($id, 'parallel');
    }
    $workers = [];
    for ($id = 9205; $id <= 9206; $id++) {
        $pipes = [];
        $command = [PHP_BINARY, __FILE__, 'race', (string)$id];
        $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, [
            'DF_PLUGIN_TEST_DATABASE' => $testDatabase, 'DF_PLUGIN_TEST_DDEV' => '1',
        ] + getenv());
        if (!is_resource($process)) {
            throw new \RuntimeException('Could not start the moderation fixture worker');
        }
        $workers[] = [$process, $pipes];
    }
    foreach ($workers as [$process, $pipes]) {
        if (trim((string)fgets($pipes[1])) !== 'ready') {
            throw new \RuntimeException('Fixture worker failed: ' . stream_get_contents($pipes[2]));
        }
    }
    foreach ($workers as [$process, $pipes]) {
        fwrite($pipes[0], "go\n");
        fclose($pipes[0]);
    }
    $actions = [];
    foreach ($workers as [$process, $pipes]) {
        $actions[] = trim(stream_get_contents($pipes[1]));
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        testCheck(proc_close($process) === 0, 'concurrent request completed ' . trim($errors));
    }
    sort($actions);
    testCheck($actions === ['blocked', 'like'], 'concurrent requests admit exactly one fifth article');
}
