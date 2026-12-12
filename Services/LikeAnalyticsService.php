<?php

namespace Acms\Plugins\DF_Like\Services;

use Acms\Modules\Get\Helpers\Entry\EntryHelper;

class LikeAnalyticsService
{
    public static function publicData(array $filters): array
    {
        return self::analytics(10, $filters, 1, 20, true);
    }

    public static function adminData(int $limit = 50, ?array $filters = null, int $historyPage = 1, int $historyPerPage = 50): array
    {
        return self::analytics($limit, $filters, $historyPage, $historyPerPage, false);
    }

    private static function analytics(int $limit, ?array $filters, int $historyPage, int $historyPerPage, bool $public): array
    {
        LikeRepository::ensureTables();
        $limit = max(1, min(200, $limit));
        $historyPerPage = max(1, min(200, $historyPerPage));
        $historyPage = max(1, $historyPage);
        $filters = $filters ?: LikeRepository::filtersFromInput('', '');
        [$logWhere, $logParams] = self::logFilterWhere($filters, 'log', $public);
        [$likeWhere, $likeParams] = self::likeFilterWhere($filters, 'liked', $public);
        $hasPeriod = $filters['start_date'] !== '' || $filters['end_date'] !== '';

        $summary = \DB::query([
            'sql' => 'SELECT
                COUNT(*) AS active_likes,
                COUNT(DISTINCT like_object_type, like_object_id) AS liked_targets
                FROM `' . LikeRepository::table('df_like') . '` AS liked' . $likeWhere,
            'params' => $likeParams,
        ], 'row') ?: [];

        $events = \DB::query([
            'sql' => 'SELECT
                COUNT(*) AS total_events,
                SUM(CASE WHEN log_action = \'like\' THEN 1 ELSE 0 END) AS like_events,
                SUM(CASE WHEN log_action = \'unlike\' THEN 1 ELSE 0 END) AS unlike_events,
                SUM(CASE WHEN log_created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) THEN 1 ELSE 0 END) AS events_7d,
                SUM(CASE WHEN log_action = \'like\' AND log_created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) THEN 1 ELSE 0 END) AS likes_7d
                FROM `' . LikeRepository::table('df_like_log') . '` AS log' . $logWhere,
            'params' => $logParams,
        ], 'row') ?: [];

        $ranking = self::rankingRows($filters, $limit, $hasPeriod, $public);
        [$historyWhere, $historyParams] = self::historyKeywordWhere($logWhere, $logParams, $filters);
        $historyTotal = (int)\DB::query([
            'sql' => 'SELECT COUNT(*) FROM `' . LikeRepository::table('df_like_log') . '` AS log
                LEFT JOIN `' . LikeRepository::table('entry') . '` AS entry ON entry.entry_id = log.log_entry_id
                ' . $historyWhere,
            'params' => $historyParams,
        ], 'one');
        $historyTotalPages = max(1, (int)ceil($historyTotal / $historyPerPage));
        $historyPage = min($historyPage, $historyTotalPages);
        $historyOffset = ($historyPage - 1) * $historyPerPage;

        $history = \DB::query([
            'sql' => 'SELECT log.log_id, log.log_blog_id, log.log_entry_id, log.log_object_type, log.log_object_id, log.log_action, log.log_user_id, log.log_visitor_hash, log.log_referer, log.log_created_at, entry.entry_title
                FROM `' . LikeRepository::table('df_like_log') . '` AS log
                LEFT JOIN `' . LikeRepository::table('entry') . '` AS entry ON entry.entry_id = log.log_entry_id
                ' . $historyWhere . '
                ORDER BY log_created_at DESC, log_id DESC
                LIMIT ' . $historyPerPage . ' OFFSET ' . $historyOffset,
            'params' => $historyParams,
        ], 'all') ?: [];

        [$dailyWhere, $dailyParams] = $logWhere
            ? [$hasPeriod ? $logWhere : $logWhere . ' AND log.log_created_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)', $logParams]
            : ['WHERE log.log_created_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)', []];
        $daily = \DB::query([
            'sql' => 'SELECT DATE(log.log_created_at) AS date,
                SUM(CASE WHEN log_action = \'like\' THEN 1 ELSE 0 END) AS likes,
                SUM(CASE WHEN log_action = \'unlike\' THEN 1 ELSE 0 END) AS unlikes,
                COUNT(*) AS total
                FROM `' . LikeRepository::table('df_like_log') . '` AS log
                ' . $dailyWhere . '
                GROUP BY DATE(log.log_created_at)
                ORDER BY date ASC',
            'params' => $dailyParams,
        ], 'all') ?: [];

        return [
            'summary' => [
                'active_likes' => (int)($summary['active_likes'] ?? 0),
                'liked_targets' => (int)($summary['liked_targets'] ?? 0),
                'total_events' => (int)($events['total_events'] ?? 0),
                'like_events' => (int)($events['like_events'] ?? 0),
                'unlike_events' => (int)($events['unlike_events'] ?? 0),
                'events_7d' => (int)($events['events_7d'] ?? 0),
                'likes_7d' => (int)($events['likes_7d'] ?? 0),
            ],
            'ranking' => array_map([self::class, 'normalizeRow'], $ranking),
            'history' => self::historyRows($history, !$public && !empty($filters['admin_visitor_controls'])),
            'history_total' => $historyTotal,
            'history_page' => $historyPage,
            'history_per_page' => $historyPerPage,
            'history_total_pages' => $historyTotalPages,
            'daily' => array_map([self::class, 'normalizeRow'], $daily),
            'errors' => $public ? [] : array_map([self::class, 'normalizeRow'], LikeErrorLogger::recent(20, $filters['blog_ids'] ?? [])),
            'filters' => $filters,
        ];
    }

    public static function csvRows(string $type, array $filters): array
    {
        if ($type === 'history') {
            [$where, $params] = self::logFilterWhere($filters, 'log');
            [$where, $params] = self::historyKeywordWhere($where, $params, $filters);
            $rows = \DB::query([
                'sql' => 'SELECT log.log_created_at AS created_at, log.log_action AS action, log.log_blog_id AS blog_id, log.log_entry_id AS entry_id, entry.entry_title AS entry_title, log.log_object_type AS object_type, log.log_object_id AS object_id, log.log_user_id AS user_id, log.log_referer AS referer
                    FROM `' . LikeRepository::table('df_like_log') . '` AS log
                    LEFT JOIN `' . LikeRepository::table('entry') . '` AS entry ON entry.entry_id = log.log_entry_id
                    ' . $where . '
                    ORDER BY log.log_created_at DESC, log.log_id DESC
                    LIMIT 5000',
                'params' => $params,
            ], 'all') ?: [];
            return array_map([self::class, 'csvNormalize'], $rows);
        }

        return array_map([self::class, 'csvNormalize'], self::rankingRows($filters, 5000, $filters['start_date'] !== '' || $filters['end_date'] !== ''));
    }

    public static function publicRankingRows(array $filters, int $limit, bool $periodMode = false): array
    {
        LikeRepository::ensureTables();
        $limit = max(1, min(50, $limit));
        $rows = self::withEntryImages(array_map([self::class, 'normalizeRow'], self::rankingRows($filters, $limit, $periodMode, true)));

        return array_map(function ($row, $index) {
            $entryId = (int)($row['like_entry_id'] ?? 0);
            $blogId = (int)($row['like_blog_id'] ?? 0);
            $title = (string)($row['entry_title'] ?? '');
            if ($title === '') {
                $title = $entryId > 0 ? 'entry:' . $entryId : '-';
            }

            return [
                'rank' => $index + 1,
                'entry_id' => $entryId,
                'blog_id' => $blogId,
                'entry_title' => $title,
                'entry_url' => (string)($row['entry_url'] ?? ''),
                'like_count' => (int)($row['count'] ?? 0),
                'entry_image' => $row['entry_image'] ?? null,
                'entry_image_path' => (string)($row['entry_image_path'] ?? ''),
                'entry_image_thumbnail' => (string)($row['entry_image_thumbnail'] ?? ''),
                'entry_image_alt' => (string)($row['entry_image_alt'] ?? ''),
                'entry_image_width' => (int)($row['entry_image_width'] ?? 0),
                'entry_image_height' => (int)($row['entry_image_height'] ?? 0),
                'entry_image_ratio' => (string)($row['entry_image_ratio'] ?? ''),
                'entry_image_focal_x' => (string)($row['entry_image_focal_x'] ?? ''),
                'entry_image_focal_y' => (string)($row['entry_image_focal_y'] ?? ''),
            ];
        }, $rows, array_keys($rows));
    }

    public static function deleteLogs(array $filters): int
    {
        LikeRepository::ensureTables();
        [$where, $params] = self::logFilterWhere($filters, 'log');
        if ($where === '') {
            return 0;
        }
        $result = \DB::query([
            'sql' => 'DELETE log FROM `' . LikeRepository::table('df_like_log') . '` AS log ' . $where,
            'params' => $params,
        ], 'exec');
        if ($result === false) {
            throw new \RuntimeException('いいね履歴を削除できませんでした。');
        }
        return (int)\DB::affected_rows();
    }

    private static function rankingRows(array $filters, int $limit, bool $periodMode, bool $public = false): array
    {
        if ($periodMode) {
            [$where, $params] = self::logFilterWhere($filters, 'log', $public);
            [$where, $params] = self::rankingKeywordWhere($where, $params, $filters, 'log', 'entry', true);
            return \DB::query([
                'sql' => 'SELECT log.log_blog_id AS like_blog_id, log.log_entry_id AS like_entry_id, log.log_object_type AS like_object_type, log.log_object_id AS like_object_id, entry.entry_id, entry.entry_title, entry.entry_primary_image,
                        SUM(CASE WHEN log.log_action = \'like\' THEN 1 WHEN log.log_action = \'unlike\' THEN -1 ELSE 0 END) AS count
                    FROM `' . LikeRepository::table('df_like_log') . '` AS log
                    LEFT JOIN `' . LikeRepository::table('entry') . '` AS entry ON entry.entry_id = log.log_entry_id
                    ' . $where . '
                    GROUP BY log.log_blog_id, log.log_entry_id, log.log_object_type, log.log_object_id, entry.entry_id, entry.entry_title, entry.entry_primary_image
                    HAVING count > 0
                    ORDER BY count DESC, log.log_entry_id DESC
                    LIMIT ' . $limit,
                'params' => $params,
            ], 'all') ?: [];
        }

        [$where, $params] = self::likeFilterWhere($filters, 'liked', $public);
        [$where, $params] = self::rankingKeywordWhere($where, $params, $filters, 'liked', 'entry', false);
        return \DB::query([
            'sql' => 'SELECT liked.like_blog_id, liked.like_entry_id, liked.like_object_type, liked.like_object_id, entry.entry_id, entry.entry_title, entry.entry_primary_image, COUNT(*) AS count
                FROM `' . LikeRepository::table('df_like') . '` AS liked
                LEFT JOIN `' . LikeRepository::table('entry') . '` AS entry ON entry.entry_id = liked.like_entry_id
                ' . $where . '
                GROUP BY liked.like_blog_id, liked.like_entry_id, liked.like_object_type, liked.like_object_id, entry.entry_id, entry.entry_title, entry.entry_primary_image
                ORDER BY count DESC, liked.like_entry_id DESC
                LIMIT ' . $limit,
            'params' => $params,
        ], 'all') ?: [];
    }

    private static function withEntryImages(array $rows): array
    {
        if (!$rows) {
            return [];
        }

        $helper = new EntryHelper([
            'bid' => defined('BID') ? (int)BID : null,
            'config' => [],
        ]);
        $entryRows = array_values(array_filter(array_map(static function ($row) {
            $entryId = (int)($row['entry_id'] ?? $row['like_entry_id'] ?? 0);
            if ($entryId <= 0) {
                return null;
            }
            return [
                'entry_id' => $entryId,
                'entry_primary_image' => (string)($row['entry_primary_image'] ?? ''),
            ];
        }, $rows)));

        $fieldMainImageData = $entryRows ? $helper->eagerLoad($entryRows, [
            'includeMainImage' => true,
            'mainImageTarget' => 'field',
        ]) : [];
        $unitMainImageData = $entryRows ? $helper->eagerLoad($entryRows, [
            'includeMainImage' => true,
            'mainImageTarget' => 'unit',
        ]) : [];

        foreach ($rows as $index => $row) {
            $entryId = (int)($row['entry_id'] ?? $row['like_entry_id'] ?? 0);
            $image = null;
            if ($entryId > 0 && isset($fieldMainImageData['mainImage'])) {
                $image = $helper->buildMainImage((string)($row['entry_primary_image'] ?? ''), $entryId, $fieldMainImageData['mainImage']);
            }
            if (!$image && $entryId > 0 && isset($unitMainImageData['mainImage'])) {
                $image = $helper->buildMainImage((string)($row['entry_primary_image'] ?? ''), $entryId, $unitMainImageData['mainImage']);
            }
            $rows[$index] = array_merge($row, self::entryImageVars($image));
        }

        return $rows;
    }

    private static function entryImageVars(?array $image): array
    {
        if (!$image) {
            return [
                'entry_image' => null,
                'entry_image_path' => '',
                'entry_image_thumbnail' => '',
                'entry_image_alt' => '',
                'entry_image_width' => 0,
                'entry_image_height' => 0,
                'entry_image_ratio' => '',
                'entry_image_focal_x' => '',
                'entry_image_focal_y' => '',
            ];
        }
        $path = self::publicImageUrl((string)($image['path'] ?? ''), (string)($image['type'] ?? ''));
        $thumbnail = self::publicImageUrl((string)($image['thumbnail'] ?? ''), (string)($image['type'] ?? ''));

        return [
            'entry_image' => $image,
            'entry_image_path' => $path,
            'entry_image_thumbnail' => $thumbnail,
            'entry_image_alt' => (string)($image['alt'] ?? ''),
            'entry_image_width' => (int)($image['width'] ?? 0),
            'entry_image_height' => (int)($image['height'] ?? 0),
            'entry_image_ratio' => (string)($image['ratio'] ?? ''),
            'entry_image_focal_x' => (string)($image['focalX'] ?? ''),
            'entry_image_focal_y' => (string)($image['focalY'] ?? ''),
        ];
    }

    private static function publicImageUrl(string $path, string $type): string
    {
        $path = trim($path);
        if ($path === '' || preg_match('@^(?:https?:)?//@', $path) || strpos($path, '/') === 0) {
            return $path;
        }

        $base = $type === 'media' && defined('MEDIA_LIBRARY_DIR') ? MEDIA_LIBRARY_DIR : (defined('ARCHIVES_DIR') ? ARCHIVES_DIR : '');
        if ($base === '') {
            return $path;
        }

        return '/' . trim($base, '/') . '/' . ltrim($path, '/');
    }

    public static function blogFilterWhere(array $filters, string $alias, string $column): array
    {
        $blogIds = array_values(array_filter(array_map('intval', $filters['blog_ids'] ?? [])));
        if (!$blogIds) {
            return ['', []];
        }
        $placeholders = [];
        $params = [];
        foreach ($blogIds as $index => $id) {
            $key = 'blog_scope_' . $column . '_' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $id;
        }
        return [$alias . '.' . $column . ' IN (' . implode(',', $placeholders) . ')', $params];
    }

    private static function publicEntryCondition(string $prefix, array &$params): string
    {
        $now = date('Y-m-d H:i:s', function_exists('requestTime') ? requestTime() : time());
        $params['visible_start'] = $params['visible_end'] = $now;
        return 'EXISTS (SELECT 1 FROM `' . LikeRepository::table('entry') . '` AS visible
            WHERE visible.entry_id = ' . $prefix . '_entry_id
            AND visible.entry_blog_id = ' . $prefix . '_blog_id
            AND visible.entry_status = \'open\' AND visible.entry_members_only <> \'on\'
            AND visible.entry_start_datetime <= :visible_start AND visible.entry_end_datetime >= :visible_end
            AND visible.entry_approval <> \'pre_approval\'
            AND (visible.entry_current_rev_id > 0 OR visible.entry_reserve_rev_id = 0))';
    }

    private static function logFilterWhere(array $filters, string $alias, bool $public = false): array
    {
        $where = [];
        $params = [];
        if ($public) {
            $where[] = self::publicEntryCondition($alias . '.log', $params);
        }
        if (!empty($filters['start_date'])) {
            $where[] = $alias . '.log_created_at >= :start_date';
            $params['start_date'] = $filters['start_date'] . ' 00:00:00';
        }
        if (!empty($filters['end_date'])) {
            $where[] = $alias . '.log_created_at <= :end_date';
            $params['end_date'] = $filters['end_date'] . ' 23:59:59';
        }
        [$blogWhere, $blogParams] = self::blogFilterWhere($filters, $alias, 'log_blog_id');
        if ($blogWhere !== '') {
            $where[] = $blogWhere;
            $params = array_merge($params, $blogParams);
        }
        return [$where ? ' WHERE ' . implode(' AND ', $where) : '', $params];
    }

    private static function likeFilterWhere(array $filters, string $alias, bool $public = false): array
    {
        [$blogWhere, $params] = self::blogFilterWhere($filters, $alias, 'like_blog_id');
        $where = $blogWhere ? ' WHERE ' . $blogWhere : '';
        if ($public) {
            $where = self::appendWhere($where, self::publicEntryCondition($alias . '.like', $params));
        }
        return [$where, $params];
    }

    private static function historyKeywordWhere(string $where, array $params, array $filters): array
    {
        if (isset($filters['history_visitor'], $filters['history_blog_id'])) {
            $where = self::appendWhere($where, 'log.log_visitor_hash = :history_visitor AND log.log_blog_id = :history_blog_id');
            $params['history_visitor'] = $filters['history_visitor'];
            $params['history_blog_id'] = $filters['history_blog_id'];
        }
        $keyword = self::keyword($filters);
        if ($keyword === '') {
            return [$where, $params];
        }
        $keys = self::keywordParams($params, 'keyword_history', $keyword, 6);
        $condition = '(entry.entry_title LIKE :' . $keys[0] .
            ' OR CAST(log.log_entry_id AS CHAR) LIKE :' . $keys[1] .
            ' OR CAST(log.log_object_id AS CHAR) LIKE :' . $keys[2] .
            ' OR CONCAT(log.log_object_type, \':\', log.log_object_id) LIKE :' . $keys[3] .
            ' OR log.log_referer LIKE :' . $keys[4] .
            ' OR log.log_visitor_hash LIKE :' . $keys[5] . ')';
        return [self::appendWhere($where, $condition), $params];
    }

    private static function rankingKeywordWhere(string $where, array $params, array $filters, string $alias, string $entryAlias, bool $isLog): array
    {
        $keyword = self::keyword($filters);
        if ($keyword === '') {
            return [$where, $params];
        }
        $keys = self::keywordParams($params, 'keyword_ranking_' . $alias, $keyword, 4);
        $entryColumn = $isLog ? $alias . '.log_entry_id' : $alias . '.like_entry_id';
        $objectTypeColumn = $isLog ? $alias . '.log_object_type' : $alias . '.like_object_type';
        $objectIdColumn = $isLog ? $alias . '.log_object_id' : $alias . '.like_object_id';
        $condition = '(' . $entryAlias . '.entry_title LIKE :' . $keys[0] .
            ' OR CAST(' . $entryColumn . ' AS CHAR) LIKE :' . $keys[1] .
            ' OR CAST(' . $objectIdColumn . ' AS CHAR) LIKE :' . $keys[2] .
            ' OR CONCAT(' . $objectTypeColumn . ', \':\', ' . $objectIdColumn . ') LIKE :' . $keys[3] . ')';
        return [self::appendWhere($where, $condition), $params];
    }

    private static function keywordParams(array &$params, string $prefix, string $keyword, int $count): array
    {
        $keys = [];
        for ($i = 0; $i < $count; $i++) {
            $key = $prefix . '_' . $i;
            $params[$key] = '%' . $keyword . '%';
            $keys[] = $key;
        }
        return $keys;
    }

    private static function appendWhere(string $where, string $condition): string
    {
        return $where === '' ? ' WHERE ' . $condition : $where . ' AND ' . $condition;
    }

    private static function keyword(array $filters): string
    {
        return trim((string)($filters['keyword'] ?? ''));
    }

    private static function csvNormalize(array $row): array
    {
        foreach ($row as $key => $value) {
            if ($value === null) {
                $row[$key] = '';
            }
        }
        return $row;
    }

    private static function historyRows(array $rows, bool $adminControls): array
    {
        if (!$adminControls) {
            return array_map([self::class, 'normalizeRow'], $rows);
        }

        $permissions = [];
        $visitors = [];
        foreach ($rows as &$row) {
            $hash = (string)$row['log_visitor_hash'];
            $row = self::normalizeRow($row);
            $blogId = (int)$row['log_blog_id'];
            $permissions[$blogId] = $permissions[$blogId] ?? LikeAdminAccess::canManage($blogId);
            $row['can_manage_visitor'] = $permissions[$blogId] && preg_match('/\A[a-f0-9]{64}\z/', $hash) === 1;
            if ($row['can_manage_visitor']) {
                $row['visitor_hash'] = $hash;
                $visitors[$blogId][$hash] = $hash;
            }
        }
        unset($row);

        $blocks = LikeVisitorModeration::activeForVisitors($visitors);
        foreach ($rows as &$row) {
            if ($row['can_manage_visitor']) {
                $row['visitor_block'] = $blocks[$row['log_blog_id']][$row['visitor_hash']] ?? null;
            }
        }
        unset($row);
        return $rows;
    }

    private static function normalizeRow(array $row): array
    {
        foreach ($row as $key => $value) {
            if (is_numeric($value) && preg_match('/(^|_)(id|count|likes|unlikes|total|events|7d)$/', $key)) {
                $row[$key] = (int)$value;
            }
        }
        if (isset($row['log_visitor_hash'])) {
            $row['visitor'] = substr((string)$row['log_visitor_hash'], 0, 10);
            unset($row['log_visitor_hash']);
        }
        $entryId = (int)($row['log_entry_id'] ?? $row['like_entry_id'] ?? $row['entry_id'] ?? 0);
        $blogId = (int)($row['log_blog_id'] ?? $row['like_blog_id'] ?? $row['blog_id'] ?? 0);
        $row['entry_url'] = self::entryUrl($blogId, $entryId);
        return $row;
    }

    private static function entryUrl(int $blogId, int $entryId): string
    {
        if ($blogId <= 0 || $entryId <= 0 || !function_exists('acmsLink')) {
            return '';
        }
        return (string)acmsLink(['bid' => $blogId, 'eid' => $entryId]);
    }
}
