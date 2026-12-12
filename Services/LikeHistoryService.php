<?php

namespace Acms\Plugins\DF_Like\Services;

/** Mutations driven by historical events, with the entry locked until commit. */
final class LikeHistoryService
{
    public static function deleteLikeByLogId(int $logId, ?array $filters = null): array
    {
        LikeRepository::ensureTables();
        if ($logId <= 0) {
            throw new \RuntimeException('削除するいいね履歴が指定されていません。');
        }
        [$blogWhere, $blogParams] = LikeAnalyticsService::blogFilterWhere($filters ?: [], 'log', 'log_blog_id');

        $log = \DB::query([
            'sql' => 'SELECT log_id, log_blog_id, log_entry_id, log_object_type, log_object_id, log_action, log_visitor_hash, log_created_at
                FROM `' . LikeRepository::table('df_like_log') . '` AS log
                WHERE log_id = :log_id' . ($blogWhere ? ' AND ' . $blogWhere : '') . '
                LIMIT 1',
            'params' => array_merge(['log_id' => $logId], $blogParams),
        ], 'row') ?: [];
        if (!$log) {
            throw new \RuntimeException('削除するいいね履歴が見つかりません。');
        }
        if ((string)$log['log_action'] !== 'like') {
            throw new \RuntimeException('解除履歴からはいいねを削除できません。');
        }

        return self::withLogLock($log, static function () use ($log, $logId) {
            $params = [
                'blog_id' => (int)$log['log_blog_id'],
                'entry_id' => (int)$log['log_entry_id'],
                'object_type' => (string)$log['log_object_type'],
                'object_id' => (string)$log['log_object_id'],
                'visitor_hash' => (string)$log['log_visitor_hash'],
            ];
            self::lockEntry($params['entry_id']);
            $latest = \DB::query([
                'sql' => 'SELECT log_id FROM `' . LikeRepository::table('df_like_log') . '`
                    WHERE log_blog_id = :blog_id AND log_entry_id = :entry_id
                    AND log_object_type = :object_type AND log_object_id = :object_id
                    AND log_visitor_hash = :visitor_hash
                    ORDER BY log_created_at DESC, log_id DESC LIMIT 1 FOR UPDATE',
                'params' => $params,
            ], 'all');
            if (!is_array($latest) || !$latest) {
                throw new \RuntimeException('対象のいいね履歴を確認できませんでした。');
            }
            $deletedLike = 0;
            if ((int)$latest[0]['log_id'] === $logId) {
                $result = \DB::query([
                    'sql' => 'DELETE FROM `' . LikeRepository::table('df_like') . '`
                        WHERE like_blog_id = :blog_id AND like_entry_id = :entry_id
                        AND like_object_type = :object_type AND like_object_id = :object_id
                        AND like_visitor_hash = :visitor_hash AND like_created_at <= :created_at',
                    'params' => $params + ['created_at' => $log['log_created_at']],
                ], 'exec');
                if ($result === false) {
                    throw new \RuntimeException('いいねを削除できませんでした。');
                }
                $deletedLike = (int)\DB::affected_rows();
            }
            $result = \DB::query([
                'sql' => 'DELETE FROM `' . LikeRepository::table('df_like_log') . '`
                    WHERE log_id = :log_id AND log_blog_id = :blog_id AND log_entry_id = :entry_id
                    AND log_object_type = :object_type AND log_object_id = :object_id
                    AND log_visitor_hash = :visitor_hash AND log_action = \'like\' AND log_created_at = :created_at',
                'params' => $params + ['log_id' => $logId, 'created_at' => $log['log_created_at']],
            ], 'exec');
            if ($result === false || (int)\DB::affected_rows() !== 1) {
                throw new \RuntimeException('対象のいいね履歴を削除できませんでした。');
            }
            return [
                'deleted_like' => $deletedLike,
                'deleted_log' => 1,
                'count' => LikeRepository::count($params['object_type'], $params['object_id']),
            ];
        });
    }

    private static function withLogLock(array $row, callable $operation)
    {
        $blogId = (int)$row['log_blog_id'];
        $visitor = (string)$row['log_visitor_hash'];
        if ($blogId > 0 && preg_match('/^[a-f0-9]{64}$/D', $visitor)) {
            return LikeVisitorModeration::withVisitorLock($blogId, $visitor, $operation);
        }
        // Legacy rows may have no blog or a noncanonical visitor hash.
        $db = \DB::singleton(dsn());
        $db->beginTransaction();
        try {
            $result = $operation();
            $db->commit();
            return $result;
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    private static function lockEntry(int $entryId): void
    {
        if ($entryId <= 0) return;
        $entry = \DB::query([
            'sql' => 'SELECT entry_id FROM `' . LikeRepository::table('entry') . '` WHERE entry_id = :id FOR UPDATE',
            'params' => ['id' => $entryId],
        ], 'all');
        if (!is_array($entry)) {
            throw new \RuntimeException('対象の記事を確認できませんでした。');
        }
    }

    public static function rebuildCurrentLikesFromLogs(array $filters): array
    {
        LikeRepository::ensureTables();
        LikeSchemaService::ensure();
        [$blogWhere, $blogParams] = LikeAnalyticsService::blogFilterWhere($filters, 'log', 'log_blog_id');
        $where = $blogWhere ? 'WHERE ' . $blogWhere : '';
        $rows = \DB::query([
            'sql' => 'SELECT log_id, log_blog_id, log_entry_id, log_object_type, log_object_id, log_visitor_hash
                FROM `' . LikeRepository::table('df_like_log') . '` AS log
                ' . $where . '
                ORDER BY log_object_type ASC, log_object_id ASC, log_visitor_hash ASC,
                    log_created_at DESC, log_id DESC',
            'params' => $blogParams,
        ], 'all') ?: [];

        $seen = [];
        $summary = [
            'processed' => 0,
            'created' => 0,
            'deleted' => 0,
            'skipped' => 0,
            'failed' => 0,
            'errors' => [],
        ];

        foreach ($rows as $row) {
            $key = (string)$row['log_object_type'] . "\0" . (string)$row['log_object_id'] . "\0" . (string)$row['log_visitor_hash'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $summary['processed']++;

            try {
                $rebuild = static function () use ($row, $filters) {
                    return self::rebuildTarget($row, $filters);
                };
                $result = self::withLogLock($row, $rebuild);
                $summary[$result]++;
            } catch (\Throwable $e) {
                $summary['failed']++;
                LikeErrorLogger::log('rebuild', $e->getMessage(), [
                    'blog_id' => (int)($row['log_blog_id'] ?? 0),
                    'entry_id' => (int)($row['log_entry_id'] ?? 0),
                    'object_type' => (string)($row['log_object_type'] ?? ''),
                    'object_id' => (string)($row['log_object_id'] ?? ''),
                ]);
                if (count($summary['errors']) < 100) {
                    $summary['errors'][] = [
                        'entry_id' => (int)($row['log_entry_id'] ?? 0),
                        'message' => $e->getMessage(),
                    ];
                }
            }
        }

        return $summary;
    }

    private static function rebuildTarget(array $candidate, array $filters): string
    {
        $identity = [
            'object_type' => (string)$candidate['log_object_type'],
            'object_id' => (string)$candidate['log_object_id'],
            'visitor_hash' => (string)$candidate['log_visitor_hash'],
        ];
        // CSV import serializes writes on the real entry. Hold that lock before
        // looking up the latest event, alongside the visitor lock for public likes and undo.
        self::lockEntry((int)$candidate['log_entry_id']);
        [$scope, $scopeParams] = LikeAnalyticsService::blogFilterWhere($filters, 'log', 'log_blog_id');
        $rows = \DB::query([
            'sql' => 'SELECT log_id, log_action, log_blog_id, log_entry_id, log_user_id, log_ip_hash, log_user_agent_hash, log_created_at
                FROM `' . LikeRepository::table('df_like_log') . '` AS log
                WHERE log_object_type = :object_type AND log_object_id = :object_id AND log_visitor_hash = :visitor_hash'
                . ($scope ? ' AND ' . $scope : '') . ' ORDER BY log_created_at DESC, log_id DESC LIMIT 1 FOR UPDATE',
            'params' => $identity + $scopeParams,
        ], 'all');
        if (!is_array($rows)) {
            throw new \RuntimeException('再構築するいいね履歴を確認できませんでした。');
        }
        if (!$rows || (int)$rows[0]['log_id'] !== (int)$candidate['log_id']) {
            // An intervening undo, toggle or import has already handled this target.
            return 'skipped';
        }
        $row = $rows[0];
        if ($row['log_action'] === 'like') {
            $created = LikeRepository::insertCurrentLike($identity + [
                'blog_id' => (int)$row['log_blog_id'], 'entry_id' => (int)$row['log_entry_id'],
                'user_id' => (int)$row['log_user_id'], 'ip_hash' => (string)$row['log_ip_hash'],
                'user_agent_hash' => (string)$row['log_user_agent_hash'], 'created_at' => (string)$row['log_created_at'],
            ]);
            return $created ? 'created' : 'skipped';
        }
        if ($row['log_action'] !== 'unlike') {
            return 'skipped';
        }
        [$scope, $scopeParams] = LikeAnalyticsService::blogFilterWhere($filters, 'liked', 'like_blog_id');
        $result = \DB::query([
            'sql' => 'DELETE liked FROM `' . LikeRepository::table('df_like') . '` AS liked
                WHERE like_object_type = :object_type AND like_object_id = :object_id AND like_visitor_hash = :visitor_hash'
                . ($scope ? ' AND ' . $scope : ''),
            'params' => $identity + $scopeParams,
        ], 'exec');
        if ($result === false) {
            throw new \RuntimeException('再構築で現在のいいねを削除できませんでした。');
        }
        return LikeRepository::rowCount() > 0 ? 'deleted' : 'skipped';
    }
}
