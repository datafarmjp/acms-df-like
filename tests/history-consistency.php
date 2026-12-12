<?php
namespace Acms\Plugins\DF_Like\Services {
    class LikeSchemaService { public static function isReady() { return true; } }
    class LikeErrorLogger { public static function log($source, $error, $context) { throw new RuntimeException($error); } public static function recent(...$args) { return []; } }
}
namespace Acms\Modules\Get\Helpers\Entry {
    class EntryHelper { public function eagerLoad(...$args) { return []; } }
}
namespace {
    use Acms\Plugins\DF_Like\Services\LikeRepository as Likes;
    use Acms\Plugins\DF_Like\Services\LikeAnalyticsService as Analysis;
    require dirname(__DIR__).'/Services/LikeRepository.php';
    require dirname(__DIR__).'/Services/LikeAnalyticsService.php';
    require dirname(__DIR__).'/Services/LikeHistoryService.php';
    require dirname(__DIR__).'/Services/LikeImportService.php';
    require dirname(__DIR__).'/Services/LikeVisitorModeration.php';
    function sessionWithAdministration($id) { return $id === 1; }
    function dsn() { return []; }
    function requestTime() { return strtotime('2026-11-10 00:00:00'); }
    function check($ok) { if (!$ok) throw new RuntimeException('Failed at line '.debug_backtrace()[0]['line']); }
    class DB {
        public static PDO $db;
        public static int $affected;
        public static string $fail = '';
        public static function singleton($dsn) { return self::$db; }
        public static function affected_rows() { return self::$affected; }
        public static function query($query, $mode) {
            $sql = $query['sql'];
            if (self::$fail && str_contains($sql,self::$fail)) return false;
            // Translate only MySQL-specific syntax for the in-memory fixture.
            $sql = str_replace([' FOR UPDATE','DELETE log FROM','COUNT(DISTINCT like_object_type, like_object_id)'],
                ['', 'DELETE FROM', 'COUNT(DISTINCT like_object_id)'], $sql);
            $sql = preg_replace('/DATE_SUB\((?:NOW|CURDATE)\(\), INTERVAL \d+ DAY\)/', "'2026-10-29'", $sql);
            $sql = str_replace('ON DUPLICATE KEY UPDATE visitor_hash = VALUES(visitor_hash)', 'ON CONFLICT DO NOTHING', $sql);
            $stmt = self::$db->prepare($sql);
            $stmt->execute($query['params']);
            self::$affected = $stmt->rowCount();
            return match ($mode) {
                'one' => $stmt->fetchColumn(), 'row' => $stmt->fetch(PDO::FETCH_ASSOC),
                'all' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'exec' => true,
            };
        }
    }
    $db = DB::$db = new PDO('sqlite::memory:');
    $db->exec("CREATE TABLE entry (entry_id INTEGER PRIMARY KEY, entry_blog_id DEFAULT 1, entry_title, entry_primary_image,
        entry_status DEFAULT 'open', entry_members_only DEFAULT 'off', entry_start_datetime DEFAULT '2000', entry_end_datetime DEFAULT '3000',
        entry_approval DEFAULT 'none', entry_current_rev_id DEFAULT 1, entry_reserve_rev_id DEFAULT 0);
        CREATE TABLE df_like (like_blog_id INTEGER, like_entry_id INTEGER, like_object_type, like_object_id TEXT, like_visitor_hash, like_created_at);
        CREATE TABLE df_like_log (log_id INTEGER PRIMARY KEY, log_blog_id INTEGER, log_entry_id INTEGER, log_object_type, log_object_id TEXT,
            log_action, log_user_id, log_visitor_hash, log_referer, log_created_at);");
    foreach (['', "entry_status='close'", "entry_members_only='on'", "entry_start_datetime='2027'", "entry_end_datetime='2025'",
        "entry_approval='pre_approval'", "entry_current_rev_id=0, entry_reserve_rev_id=1", 'deleted'] as $i=>$condition) {
        $id = $i+1;
        if ($condition !== 'deleted') {
            $db->exec("INSERT INTO entry (entry_id,entry_title) VALUES ($id,'Title$id')");
            if ($condition) $db->exec("UPDATE entry SET $condition WHERE entry_id=$id");
        }
        $db->exec("INSERT INTO df_like VALUES (1,$id,'entry',$id,'v','2026-11-03');
            INSERT INTO df_like_log VALUES ($id,1,$id,'entry',$id,'like',0,'v','','2026-11-03')");
    }
    $filters = ['start_date'=>'','end_date'=>'','blog_ids'=>[1]];
    foreach ([false,true] as $period) {
        $ranking = Analysis::publicRankingRows($filters,1,$period);
        check(array_column($ranking,'entry_title') === ['Title1']);
    }
    $data = Analysis::publicData($filters);
    check($data['summary']['active_likes'] === 1 && $data['history_total'] === 1 && $data['daily'][0]['likes'] === 1);
    check(count(Analysis::adminData(50,$filters)['ranking']) === 8);
    $db->exec("INSERT INTO df_like_log VALUES (9,1,1,'entry',1,'like',0,'v','','2026-11-01'),
        (10,1,1,'entry',1,'unlike',0,'v','','2026-11-02')");
    $deleted = Likes::deleteLikeByLogId(9,$filters);
    check($deleted['deleted_like'] === 0 && $deleted['deleted_log'] === 1 && $deleted['count'] === 1);
    foreach (['DELETE FROM `df_like`','DELETE FROM `df_like_log`','DELETE log FROM'] as $failure) {
        DB::$fail = $failure;
        try {
            $failure === 'DELETE log FROM' ? Likes::deleteLogs($filters) : Likes::deleteLikeByLogId(1,$filters);
            throw new LogicException('Failure was ignored');
        } catch (RuntimeException $error) {
            check(!$db->inTransaction() && Likes::count('entry','1') === 1 && $db->query('SELECT COUNT(*) FROM df_like_log')->fetchColumn() === 9);
        }
    }
    DB::$fail = '';
    check(Likes::deleteLikeByLogId(1,$filters) === ['deleted_like'=>1,'deleted_log'=>1,'count'=>0]);
    check(Likes::deleteLogs($filters) === 8 && Likes::deleteLogs($filters) === 0);
    $db->exec("ALTER TABLE df_like ADD like_id INTEGER DEFAULT 1;
        ALTER TABLE df_like ADD like_user_id;
        ALTER TABLE df_like ADD like_ip_hash;
        ALTER TABLE df_like ADD like_user_agent_hash;
        ALTER TABLE df_like ADD like_updated_at;
        ALTER TABLE df_like_log ADD log_ip_hash;
        ALTER TABLE df_like_log ADD log_user_agent_hash;
        CREATE TABLE df_like_visitor_state (blog_id INTEGER, visitor_hash, PRIMARY KEY (blog_id,visitor_hash));");
    $base = ['entry_id'=>'1','visitor_key'=>'csv'];
    $first = $base + ['created_at'=>'2026-11-01 12:00:00'];
    $remove = $base + ['created_at'=>'2026-11-02 12:00:00','action'=>'unlike'];
    $last = $base + ['created_at'=>'2026-11-03 12:00:00'];
    $rows = [$first,$remove,$first,$last,$remove];
    $dry = Likes::importRows($rows,true);
    check(Likes::count('entry','1') === 0);
    $dry['dry_run'] = false;
    check(Likes::importRows($rows,false) === $dry && $dry['removed_likes'] === 1 && $dry['imported_likes'] === 2);
    check(Likes::deleteLikeByLogId(1,$filters)['deleted_like'] === 0);
    check(Likes::deleteLikeByLogId(3,$filters)['deleted_like'] === 1);
    check(Likes::count('entry','1') === 0);
    echo "PASS public visibility, latest-event deletion, rollback and deletion counts\n";
}
