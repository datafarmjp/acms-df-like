<?php

namespace Acms\Plugins\DF_Like\Services;

class LikeAdminAccess
{
    public static function canManage(int $blogId): bool
    {
        if ($blogId <= 0) {
            return false;
        }
        if (function_exists('sessionWithAdministration') && \sessionWithAdministration($blogId)) {
            return true;
        }
        return function_exists('roleAvailableUser') && \roleAvailableUser()
            && function_exists('roleAuthorization') && \roleAuthorization('config_edit', $blogId);
    }

    public static function requireBlog(int $blogId, array $allowedBlogIds): void
    {
        if (!in_array($blogId, $allowedBlogIds, true) || !self::canManage($blogId)) {
            throw new \RuntimeException('このブログの訪問者を管理する権限がありません。');
        }
    }

    public static function requireVisitor(string $hash): void
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $hash)) {
            throw new \RuntimeException('対象の訪問者を履歴から選んでください。');
        }
    }

    public static function historyFilters(array $filters, string $visitor, string $blog): array
    {
        if ($visitor !== '' || $blog !== '') {
            self::requireVisitor($visitor);
            $blogId = (int)$blog;
            self::requireBlog($blogId, $filters['blog_ids']);
            $filters['history_visitor'] = $visitor;
            $filters['history_blog_id'] = $blogId;
        }
        return $filters;
    }
}
