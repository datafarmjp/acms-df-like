<?php

namespace Acms\Plugins\DF_Like\Services;

// These isolated tests target the existing IP limit and insert/error handling.
// visitor-moderation-integration.php exercises moderation with real transactions.
class LikeVisitorModeration
{
    public static function withVisitorLock(int $blogId, string $visitorHash, callable $callback)
    {
        return $callback([]);
    }

    public static function blockForNewLike(array $state, string $type, string $id, string $now): ?string
    {
        return null;
    }
}
