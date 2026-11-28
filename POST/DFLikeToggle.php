<?php

namespace Acms\Plugins\DF_Like\POST;

use ACMS_POST;
use Acms\Plugins\DF_Like\Services\LikeBlogContext;
use Acms\Plugins\DF_Like\Services\LikeClientIp;
use Acms\Plugins\DF_Like\Services\LikeErrorLogger;
use Acms\Plugins\DF_Like\Services\LikeNotification;
use Acms\Plugins\DF_Like\Services\LikeRepository;
use Acms\Services\Facades\Common;

class DFLikeToggle extends ACMS_POST
{
    public $isCacheDelete = false;
    protected $isCSRF = false;

    public function post()
    {
        try {
            $objectType = $this->choice((string)$this->Post->get('object_type'), ['entry'], 'entry');
            [$entryId, $objectId, $blogId] = LikeBlogContext::entryTarget(
                (int)$this->Post->get('entry_id'), (string)$this->Post->get('object_id'), (int)$this->Post->get('blog_id')
            );
            if ($objectId === '') {
                Common::responseJson(['status' => 'failure', 'message' => 'いいね対象が指定されていません。']);
                return;
            }
            if (!LikeBlogContext::isAppEnabled($blogId)) {
                Common::responseJson(['status' => 'failure', 'message' => 'このブログではいいね拡張アプリが有効ではありません。']);
                return;
            }

            $visitorId = LikeRepository::issueVisitorId();
            $visitorHash = hash('sha256', $visitorId);
            $ipHash = hash('sha256', $this->clientIp());
            $uaHash = hash('sha256', isset($_SERVER['HTTP_USER_AGENT']) ? (string)$_SERVER['HTTP_USER_AGENT'] : '');
            $userId = defined('SUID') && (int)SUID > 0 ? (int)SUID : null;

            $result = LikeRepository::toggle([
                'blog_id' => $blogId,
                'entry_id' => $entryId,
                'object_type' => $objectType,
                'object_id' => $objectId,
                'user_id' => $userId,
            ], $visitorHash, $ipHash, $uaHash);

            if (($result['action'] ?? '') === 'blocked') {
                Common::responseJson(array_merge($result, ['status' => 'failure']));
                return;
            }
            if (($result['action'] ?? '') === 'like') {
                $notification = LikeNotification::sendOnLike([
                    'blog_id' => $blogId,
                    'entry_id' => $entryId,
                    'object_type' => $objectType,
                    'object_id' => $objectId,
                    'count' => (int)($result['count'] ?? 0),
                    'referer' => isset($_SERVER['HTTP_REFERER']) ? (string)$_SERVER['HTTP_REFERER'] : '',
                ]);
                if ($notification) {
                    $notificationContext = (array)($notification['notification_context'] ?? []);
                    $result = array_merge($result, $notification);
                    unset($result['notification_context']);
                    unset($result['notification_log_success']);
                    if (($notification['notification_status'] ?? '') !== 'success' || !empty($notification['notification_log_success'])) {
                        LikeErrorLogger::log('notification', (string)($notification['notification_message'] ?? '通知に失敗しました。'), [
                            'blog_id' => $blogId,
                            'entry_id' => $entryId,
                            'object_type' => $objectType,
                            'object_id' => $objectId,
                        ] + $notificationContext);
                    }
                }
            }

            Common::responseJson(array_merge(['status' => 'success'], $result));
        } catch (\Throwable $e) {
            if (strpos($e->getMessage(), '短時間にいいね操作が集中') === false) {
                LikeErrorLogger::log('toggle', $e->getMessage(), [
                    'blog_id' => LikeBlogContext::entryBlogId(max(0, (int)$this->Post->get('entry_id')), max(0, (int)$this->Post->get('blog_id'))),
                    'entry_id' => max(0, (int)$this->Post->get('entry_id')),
                    'object_type' => (string)$this->Post->get('object_type'),
                    'object_id' => (string)$this->Post->get('object_id'),
                ]);
            }
            Common::responseJson(['status' => 'failure', 'message' => $e->getMessage()]);
        }
    }

    private function choice(string $value, array $allowed, string $fallback): string
    {
        return in_array($value, $allowed, true) ? $value : $fallback;
    }

    private function clientIp(): string
    {
        $trustedProxies = defined('DF_LIKE_TRUSTED_PROXIES') ? constant('DF_LIKE_TRUSTED_PROXIES') : [];
        return LikeClientIp::resolve($_SERVER, is_array($trustedProxies) ? $trustedProxies : []);
    }
}
