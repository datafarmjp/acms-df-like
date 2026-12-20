<?php

namespace Acms\Plugins\DF_Like\Services;

class LikeVisitorUndo
{
    public static function preview(int $blogId, string $visitorHash, string $start, string $end): array
    {
        LikeRepository::ensureTables();
        $plan = self::plan($blogId, $visitorHash, $start, $end, false);
        $rows = [];
        foreach ($plan['entries'] as $entry) {
            $rows[] = [
                'entry_id' => $entry['entry_id'],
                'entry_title' => $entry['entry_title'],
                'like_count' => $entry['like_count'],
                'active_count' => count($entry['current_ids']),
            ];
        }
        return [
            'token' => $plan['token'],
            'rows' => $rows,
            'like_count' => array_sum(array_column($rows, 'like_count')),
            'active_count' => array_sum(array_column($rows, 'active_count')),
        ];
    }

    public static function execute(int $blogId, string $visitorHash, string $start, string $end, string $token, array $entryIds): array
    {
        $selected = [];
        foreach ($entryIds as $id) {
            if ((!is_int($id) && !is_string($id)) || !ctype_digit((string)$id) || (int)$id <= 0) {
                throw new \RuntimeException('選択された記事が不正です。');
            }
            $selected[(int)$id] = true;
        }
        if (!$selected) {
            throw new \RuntimeException('取り消す記事を選択してください。');
        }

        return LikeVisitorModeration::withVisitorLock($blogId, $visitorHash, static function () use ($blogId, $visitorHash, $start, $end, $token, $selected) {
            $plan = self::plan($blogId, $visitorHash, $start, $end, true);
            if (!hash_equals($plan['token'], $token) || array_diff_key($selected, $plan['entries'])) {
                throw new \RuntimeException('対象が変わりました。もう一度プレビューして確認してください。');
            }
            $currentIds = [];
            $logIds = [];
            foreach (array_intersect_key($plan['entries'], $selected) as $entry) {
                foreach ($entry['current_ids'] as $id) {
                    $currentIds[] = $id;
                }
                foreach ($entry['log_ids'] as $id) {
                    $logIds[] = $id;
                }
            }
            self::deleteIds('df_like', 'like', $blogId, $visitorHash, $currentIds);
            self::deleteIds('df_like_log', 'log', $blogId, $visitorHash, $logIds);
            return ['removed_likes' => count($currentIds), 'removed_logs' => count($logIds)];
        });
    }

    private static function plan(int $blogId, string $visitorHash, string $start, string $end, bool $lock): array
    {
        $start = self::timestamp($start, '00');
        $end = self::timestamp($end, '59');
        if ($blogId <= 0 || !preg_match('/^[a-f0-9]{64}$/D', $visitorHash) || $start > $end) {
            throw new \RuntimeException('対象ブログ・訪問者・開始日時と終了日時を確認してください。');
        }

        $logs = LikeRepository::table('df_like_log');
        $current = LikeRepository::table('df_like');
        $articles = LikeRepository::table('entry');
        self::checkJoinKeys($current, $logs);
        // Read the history on both sides of the period only for affected targets.
        // Timestamp ties use log_id, the same ordering as the existing rebuild.
        $history = \DB::query([
            'sql' => "SELECT COALESCE(NULLIF(h.log_entry_id, 0), legacy.entry_id, 0) AS log_entry_id,
                    h.log_object_type, h.log_object_id, h.log_id, h.log_action, h.log_created_at,
                    c.like_id, c.like_created_at, COALESCE(NULLIF(c.like_entry_id, 0), legacy.entry_id, 0) AS current_entry_id,
                    e.entry_title
                FROM `$logs` h
                INNER JOIN (
                    SELECT DISTINCT log_object_type, log_object_id FROM `$logs`
                    WHERE log_blog_id = :bid AND log_visitor_hash = :visitor
                      AND log_action = 'like' AND log_created_at BETWEEN :start AND :end
                ) targets ON targets.log_object_type = h.log_object_type AND targets.log_object_id = h.log_object_id
                LEFT JOIN `$articles` legacy ON BINARY h.log_object_type = 'entry'
                    AND legacy.entry_blog_id = h.log_blog_id AND legacy.entry_id = CAST(h.log_object_id AS UNSIGNED)
                    AND BINARY h.log_object_id = CAST(legacy.entry_id AS CHAR)
                LEFT JOIN `$current` c ON c.like_object_type = h.log_object_type AND c.like_object_id = h.log_object_id
                    AND c.like_visitor_hash = h.log_visitor_hash AND c.like_blog_id = h.log_blog_id
                LEFT JOIN `$articles` e ON e.entry_id = COALESCE(NULLIF(h.log_entry_id, 0), legacy.entry_id)
                    AND e.entry_blog_id = h.log_blog_id
                WHERE h.log_blog_id = :history_bid AND h.log_visitor_hash = :history_visitor
                  AND h.log_action IN ('like', 'unlike')
                ORDER BY log_entry_id, h.log_object_type, h.log_object_id, h.log_created_at, h.log_id"
                . ($lock ? ' FOR UPDATE' : ''),
            'params' => [
                'bid' => $blogId, 'visitor' => $visitorHash, 'start' => $start, 'end' => $end,
                'history_bid' => $blogId, 'history_visitor' => $visitorHash,
            ],
        ], 'all');
        if (!is_array($history)) {
            throw new \RuntimeException('いいね履歴を取得できませんでした。');
        }
        // A legacy object-only row is usable only when its exact numeric ID resolves
        // to a real article in this blog and all rows for the target agree on ownership.
        $owners = [];
        foreach ($history as $event) {
            $key = $event['log_object_type'] . "\0" . $event['log_object_id'];
            $id = (int)$event['log_entry_id'];
            $knownId = $owners[$key] ?? $id;
            $owners[$key] = $knownId === $id && (!$event['like_id'] || (int)$event['current_entry_id'] === $id) ? $id : 0;
        }
        $entries = [];
        $group = [];
        $previousTarget = null;
        foreach ($history as $event) {
            if (!$owners[$event['log_object_type'] . "\0" . $event['log_object_id']]) {
                continue;
            }
            $target = [$event['log_entry_id'], $event['log_object_type'], $event['log_object_id']];
            if ($previousTarget !== $target) {
                self::collect($entries, $group, null, $start, $end);
                $group = [];
                $previousTarget = $target;
            }
            if ($event['log_action'] === 'unlike') {
                self::collect($entries, $group, $event, $start, $end);
                $group = [];
            } else {
                $group[] = $event;
            }
        }
        self::collect($entries, $group, null, $start, $end);

        // A replacement current row, changed set of log IDs or edited preview
        // inputs must be confirmed again even when the counts remain identical.
        return [
            'entries' => $entries,
            'token' => hash('sha256', serialize([$blogId, $visitorHash, $start, $end, $entries])),
        ];
    }

    // A partial restore can leave one legacy table and one newly created table.
    // Never force a different equality rule when identifying rows for deletion.
    private static function checkJoinKeys(string $current, string $logs): void
    {
        $rows = \DB::query([
            'sql' => "SELECT COLUMN_NAME, COLLATION_NAME FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND (
                    (TABLE_NAME = :likes AND COLUMN_NAME IN ('like_object_type','like_object_id','like_visitor_hash'))
                    OR (TABLE_NAME = :logs AND COLUMN_NAME IN ('log_object_type','log_object_id','log_visitor_hash'))
                )",
            'params' => ['likes' => $current, 'logs' => $logs],
        ], 'all');
        $keys = is_array($rows) ? array_column($rows, 'COLLATION_NAME', 'COLUMN_NAME') : [];
        foreach (['object_type', 'object_id', 'visitor_hash'] as $field) {
            if (!isset($keys['like_' . $field], $keys['log_' . $field])
                || $keys['like_' . $field] !== $keys['log_' . $field]) {
                throw new \RuntimeException('取り消しを中止しました。いいねと履歴の照合順序が一致するか、docs/database-migration.md の手順で確認してください。');
            }
        }
    }

    /** A sequence of likes (imports can contain duplicates) and its eventual unlike. */
    private static function collect(array &$entries, array $likes, ?array $unlike, string $start, string $end): void
    {
        if (!$likes) {
            return;
        }
        $ids = [];
        foreach ($likes as $like) {
            if ($start <= $like['log_created_at'] && $like['log_created_at'] <= $end) {
                $ids[] = (int)$like['log_id'];
            }
        }
        $last = $likes[count($likes) - 1];
        $allInPeriod = count($likes) === count($ids);
        $currentId = (int)$last['like_id'];
        $currentInPeriod = $currentId && $start <= $last['like_created_at'] && $last['like_created_at'] <= $end;
        $unlikeInPeriod = $unlike && $start <= $unlike['log_created_at'] && $unlike['log_created_at'] <= $end;
        // Keep a supporting like if an out-of-period unlike or a current row
        // with a different creation period still depends on this history.
        if ($allInPeriod && (($unlike && !$unlikeInPeriod) || (!$unlike && $currentId && !$currentInPeriod))) {
            array_pop($ids);
            $allInPeriod = false;
        }
        if (!$ids) {
            return;
        }

        $entryId = (int)$last['log_entry_id'];
        if (!isset($entries[$entryId])) {
            $entries[$entryId] = [
                'entry_id' => $entryId, 'entry_title' => (string)$last['entry_title'],
                'like_count' => 0, 'log_ids' => [], 'current_ids' => [],
            ];
        }
        $entries[$entryId]['like_count'] += count($ids);
        if ($allInPeriod && $unlikeInPeriod) {
            $ids[] = (int)$unlike['log_id'];
        }
        foreach ($ids as $id) {
            $entries[$entryId]['log_ids'][] = $id;
        }
        if ($allInPeriod && !$unlike && $currentInPeriod) {
            $entries[$entryId]['current_ids'][] = $currentId;
        }
    }

    private static function timestamp(string $value, string $defaultSeconds): string
    {
        $value = str_replace('T', ' ', trim($value));
        if (strlen($value) === 16) {
            $value .= ':' . $defaultSeconds;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value);
        if (!$date || $date->format('Y-m-d H:i:s') !== $value) {
            throw new \RuntimeException('開始日時と終了日時を正しく指定してください。');
        }
        return $value;
    }

    private static function deleteIds(string $table, string $columnPrefix, int $blogId, string $visitorHash, array $ids): void
    {
        foreach (array_chunk($ids, 300) as $batch) {
            // IDs are integers from the locked server-side plan, never POST input.
            $result = \DB::query([
                'sql' => 'DELETE FROM `' . LikeRepository::table($table) . '`
                    WHERE ' . $columnPrefix . '_blog_id = :bid AND ' . $columnPrefix . '_visitor_hash = :visitor
                    AND ' . $columnPrefix . '_id IN (' . implode(',', $batch) . ')',
                'params' => ['bid' => $blogId, 'visitor' => $visitorHash],
            ], 'exec');
            if ($result === false || (int)\DB::affected_rows() !== count($batch)) {
                throw new \RuntimeException('いいねの取り消しを完了できませんでした。プレビューを更新してください。');
            }
        }
    }
}
