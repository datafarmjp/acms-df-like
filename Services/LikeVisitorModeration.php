<?php

namespace Acms\Plugins\DF_Like\Services;

class LikeVisitorModeration
{
    private const DEFAULTS = ['window_minutes' => 10, 'article_limit' => 5, 'block_minutes' => 60];
    private const FIELDS = 'blog_id, visitor_hash, LEFT(visitor_hash, 10) AS visitor, kind, reason, blocked_until, created_at';
    private const ACTIVE_CONDITION = "(kind = 'manual' OR (kind = 'auto' AND blocked_until > :now))";

    public static function settings(int $blogId): array
    {
        LikeRepository::ensureTables();
        $rows = self::query('SELECT window_minutes, article_limit, block_minutes FROM ' . self::table('df_like_moderation_setting')
            . ' WHERE blog_id = :blog_id', ['blog_id' => $blogId], 'all');
        return $rows ? array_map('intval', $rows[0]) : self::DEFAULTS;
    }

    public static function saveSettings(int $blogId, array $values): array
    {
        if ($blogId < 1) {
            throw new \InvalidArgumentException('対象ブログを指定してください。');
        }
        $params = ['blog_id' => $blogId];
        foreach (['window_minutes' => 1440, 'article_limit' => 1000, 'block_minutes' => 10080] as $key => $max) {
            $input = $values[$key] ?? null;
            if ((!is_int($input) && !is_string($input)) || !ctype_digit((string)$input) || (int)$input < 1 || (int)$input > $max) {
                throw new \InvalidArgumentException('判定時間は1〜1440分、記事数は1〜1000件、停止時間は1〜10080分で指定してください。');
            }
            $params[$key] = (int)$input;
        }
        LikeRepository::ensureTables();
        self::query('INSERT INTO ' . self::table('df_like_moderation_setting') . '
            (blog_id, window_minutes, article_limit, block_minutes) VALUES (:blog_id, :window_minutes, :article_limit, :block_minutes)
            ON DUPLICATE KEY UPDATE window_minutes = VALUES(window_minutes), article_limit = VALUES(article_limit), block_minutes = VALUES(block_minutes)', $params, 'exec');
        unset($params['blog_id']);
        return $params;
    }

    /**
     * Serialize all changes for one visitor in this blog before reading the like history.
     * The state row also exists for visitors who have never been blocked.
     */
    public static function withVisitorLock(int $blogId, string $visitorHash, callable $callback)
    {
        if ($blogId < 1 || !preg_match('/^[a-f0-9]{64}$/D', $visitorHash)) {
            throw new \InvalidArgumentException('ブログまたは訪問者を特定できません。');
        }
        LikeRepository::ensureTables();
        $db = \DB::singleton(dsn());
        $db->beginTransaction();
        try {
            $identity = ['blog_id' => $blogId, 'visitor_hash' => $visitorHash];
            $table = self::table('df_like_visitor_state');
            self::query('INSERT INTO ' . $table . ' (blog_id, visitor_hash) VALUES (:blog_id, :visitor_hash)
                ON DUPLICATE KEY UPDATE visitor_hash = VALUES(visitor_hash)', $identity, 'exec');
            $state = self::query('SELECT * FROM ' . $table . ' WHERE blog_id = :blog_id AND visitor_hash = :visitor_hash FOR UPDATE', $identity, 'row');
            if (!$state) {
                throw new \RuntimeException('訪問者の状態を確認できませんでした。');
            }
            $result = $callback($state);
            $db->commit();
            return $result;
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /** Called only inside withVisitorLock, for new likes. An unlike always remains available. */
    public static function blockForNewLike(array $state, string $objectType, string $objectId, string $now): ?string
    {
        if (self::isActive($state, $now)) {
            return self::publicMessage($state['blocked_until']);
        }

        $blogId = (int)$state['blog_id'];
        $settings = self::settings($blogId);
        $clock = new \DateTimeImmutable($now);
        $start = $clock->modify('-' . $settings['window_minutes'] . ' minutes')->format('Y-m-d H:i:s');
        $recent = self::query('SELECT COUNT(DISTINCT log_object_id) AS articles,
                MAX(log_object_id = :object_id) AS already_counted, COALESCE(MAX(log_id), 0) AS latest_id
            FROM ' . self::table('df_like_log') . "
            WHERE log_blog_id = :blog_id AND log_visitor_hash = :visitor_hash AND log_action = 'like'
            AND log_object_type = :object_type AND log_created_at BETWEEN :start AND :now AND log_id > :reset_id", [
            'object_id' => $objectId, 'blog_id' => $blogId, 'visitor_hash' => $state['visitor_hash'],
            'object_type' => $objectType, 'start' => $start, 'now' => $now, 'reset_id' => $state['reset_log_id'],
        ], 'row');
        if ((int)$recent['articles'] < $settings['article_limit'] || (bool)$recent['already_counted']) {
            return null;
        }

        $reason = sprintf('%d分以内に異なる%d記事目のいいね', $settings['window_minutes'], (int)$recent['articles'] + 1);
        $until = $clock->modify('+' . $settings['block_minutes'] . ' minutes')->format('Y-m-d H:i:s');
        self::record($state, 'auto', $reason, $now, $until, (int)$recent['latest_id']);
        return self::publicMessage($until);
    }

    public static function setManual(int $blogId, string $visitorHash, bool $block): void
    {
        self::withVisitorLock($blogId, $visitorHash, static function (array $state) use ($block) {
            $now = date('Y-m-d H:i:s');
            if ($block) {
                if ($state['kind'] !== 'manual') {
                    self::record($state, 'manual', '管理者による手動ブロック', $now, null, (int)$state['reset_log_id']);
                }
                return;
            }
            if (!self::isActive($state, $now)) {
                return;
            }
            // Use a history ID rather than a timestamp so same-second likes after release count.
            $last = self::query('SELECT COALESCE(MAX(log_id), 0) FROM ' . self::table('df_like_log')
                . ' WHERE log_blog_id = :blog_id AND log_visitor_hash = :visitor_hash', [
                'blog_id' => $state['blog_id'], 'visitor_hash' => $state['visitor_hash'],
            ], 'one');
            self::record($state, 'unblock', '管理者によるブロック解除', $now, null, (int)$last);
        });
    }

    public static function activeBlocks(int $blogId): array
    {
        return self::active($blogId, '');
    }

    /**
     * @param array<int, array<string, string>> $visitorsByBlog
     * @return array<int, array<string, array{kind: string, blocked_until: string|null}>>
     */
    public static function activeForVisitors(array $visitorsByBlog): array
    {
        $conditions = [];
        $params = ['now' => date('Y-m-d H:i:s')];
        $index = 0;
        foreach ($visitorsByBlog as $blogId => $hashes) {
            $hashParams = [];
            foreach ($hashes as $hash) {
                $name = 'visitor_' . $index++;
                $params[$name] = $hash;
                $hashParams[] = ':' . $name;
            }
            if ($hashParams) {
                $name = 'blog_' . count($conditions);
                $params[$name] = $blogId;
                $conditions[] = '(blog_id = :' . $name . ' AND visitor_hash IN (' . implode(', ', $hashParams) . '))';
            }
        }
        if (!$conditions) {
            return [];
        }

        LikeRepository::ensureTables();
        $rows = self::query('SELECT blog_id, visitor_hash, kind, blocked_until FROM ' . self::table('df_like_visitor_state')
            . ' WHERE ' . self::ACTIVE_CONDITION . ' AND (' . implode(' OR ', $conditions) . ')', $params, 'all');
        $blocks = [];
        foreach ($rows as $row) {
            $blocks[(int)$row['blog_id']][$row['visitor_hash']] = ['kind' => $row['kind'], 'blocked_until' => $row['blocked_until']];
        }
        return $blocks;
    }

    public static function isKnown(int $blogId, string $visitorHash): bool
    {
        // The state survives undo; old installations may have only a history row.
        $rows = self::query('SELECT 1 FROM ' . self::table('df_like_visitor_state') . '
            WHERE blog_id = :bid AND visitor_hash = :visitor
            UNION ALL SELECT 1 FROM ' . self::table('df_like_log') . '
            WHERE log_blog_id = :log_bid AND log_visitor_hash = :log_visitor LIMIT 1', [
            'bid' => $blogId, 'visitor' => $visitorHash, 'log_bid' => $blogId, 'log_visitor' => $visitorHash,
        ], 'all');
        return !empty($rows);
    }

    public static function status(int $blogId, string $visitorHash): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $visitorHash)) {
            return null;
        }
        return self::active($blogId, $visitorHash)[0] ?? null;
    }

    private static function active(int $blogId, string $visitorHash): array
    {
        LikeRepository::ensureTables();
        $sql = 'SELECT ' . self::FIELDS . ' FROM ' . self::table('df_like_visitor_state')
            . ' WHERE blog_id = :blog_id AND ' . self::ACTIVE_CONDITION;
        $params = ['blog_id' => $blogId, 'now' => date('Y-m-d H:i:s')];
        if ($visitorHash !== '') {
            $sql .= ' AND visitor_hash = :visitor_hash';
            $params['visitor_hash'] = $visitorHash;
        }
        return self::query($sql . ' ORDER BY created_at DESC, visitor_hash', $params, 'all');
    }

    public static function history(int $blogId, string $visitorHash = ''): array
    {
        LikeRepository::ensureTables();
        $sql = 'SELECT event_id, ' . self::FIELDS . ' FROM ' . self::table('df_like_moderation_log') . ' WHERE blog_id = :blog_id';
        $params = ['blog_id' => $blogId];
        if ($visitorHash !== '') {
            $sql .= ' AND visitor_hash = :visitor_hash';
            $params['visitor_hash'] = $visitorHash;
        }
        return self::query($sql . ' ORDER BY event_id DESC LIMIT 50', $params, 'all');
    }

    private static function isActive(array $state, string $now): bool
    {
        return $state['kind'] === 'manual' || ($state['kind'] === 'auto' && $state['blocked_until'] > $now);
    }

    private static function publicMessage(?string $until): string
    {
        return $until !== null ? $until . ' まで新しいいいねを一時停止しています。' : '現在、このブラウザからの新しいいいねは受け付けていません。';
    }

    private static function record(array $state, string $kind, string $reason, string $now, ?string $until, int $resetId): void
    {
        $params = [
            'blog_id' => $state['blog_id'], 'visitor_hash' => $state['visitor_hash'], 'kind' => $kind,
            'reason' => $reason, 'created_at' => $now, 'blocked_until' => $until,
        ];
        self::query('UPDATE ' . self::table('df_like_visitor_state') . '
            SET kind = :kind, reason = :reason, created_at = :created_at, blocked_until = :blocked_until, reset_log_id = :reset_id
            WHERE blog_id = :blog_id AND visitor_hash = :visitor_hash', $params + ['reset_id' => $resetId], 'exec');
        self::query('INSERT INTO ' . self::table('df_like_moderation_log') . '
            (blog_id, visitor_hash, kind, reason, created_at, blocked_until)
            VALUES (:blog_id, :visitor_hash, :kind, :reason, :created_at, :blocked_until)', $params, 'exec');
    }

    private static function table(string $name): string
    {
        return '`' . LikeRepository::table($name) . '`';
    }

    private static function query(string $sql, array $params, string $mode)
    {
        $result = \DB::query(['sql' => $sql, 'params' => $params], $mode);
        if ($result === false) {
            throw new \RuntimeException('訪問者のブロック情報を取得または保存できませんでした。');
        }
        return $result;
    }
}
