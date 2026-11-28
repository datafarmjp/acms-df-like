<?php

namespace Acms\Plugins\DF_Like\POST;

use ACMS_POST;
use Acms\Plugins\DF_Like\Services\LikeAdminAccess;
use Acms\Plugins\DF_Like\Services\LikeRepository;
use Acms\Plugins\DF_Like\Services\LikeVisitorModeration;
use Acms\Plugins\DF_Like\Services\LikeVisitorUndo;
use Acms\Services\Facades\Common;

class DFLikeVisitorAdmin extends ACMS_POST
{
    public $isCacheDelete = false;

    public function post()
    {
        try {
            if (!LikeAdminAccess::canManage(BID)) {
                throw new \RuntimeException('訪問者を管理する権限がありません。');
            }
            $target = (string)$this->Post->get('blog_id');
            $blogId = $target === '' ? (int)BID : (int)$target;
            $scope = LikeRepository::filtersFromInput('', '', LikeRepository::analyticsScope(BID), BID);
            LikeAdminAccess::requireBlog($blogId, $scope['blog_ids']);
            LikeRepository::ensureTables();
            $data = $this->dispatch((string)$this->Post->get('op'), $blogId, (string)$this->Post->get('visitor_hash'));
            Common::responseJson(['status' => 'success', 'data' => $data]);
        } catch (\Throwable $e) {
            Common::responseJson(['status' => 'failure', 'message' => $e->getMessage()]);
        }
    }

    private function dispatch(string $op, int $blogId, string $visitor): array
    {
        if ($op === 'save_settings') {
            $values = [];
            foreach (['window_minutes', 'article_limit', 'block_minutes'] as $field) {
                $values[$field] = (string)$this->Post->get($field);
            }
            return LikeVisitorModeration::saveSettings($blogId, $values);
        }

        if ($op !== 'overview' || $visitor !== '') {
            LikeAdminAccess::requireVisitor($visitor);
        }
        if ($op === 'overview') {
            return [
                'blog_id' => $blogId,
                'settings' => LikeVisitorModeration::settings($blogId),
                'blocks' => LikeVisitorModeration::activeBlocks($blogId),
                'history' => LikeVisitorModeration::history($blogId, $visitor),
                'current' => $visitor === '' ? null : LikeVisitorModeration::status($blogId, $visitor),
            ];
        }
        if ($op === 'status') {
            return ['current' => LikeVisitorModeration::status($blogId, $visitor)];
        }
        if (in_array($op, ['block', 'unblock', 'undo'], true) && (string)$this->Post->get('confirm') !== '1') {
            throw new \RuntimeException('操作の確認が必要です。');
        }
        if ($op === 'block' || $op === 'unblock') {
            if (!LikeVisitorModeration::isKnown($blogId, $visitor)) {
                throw new \RuntimeException('対象ブログにこの訪問者の記録が見つかりません。');
            }
            LikeVisitorModeration::setManual($blogId, $visitor, $op === 'block');
            return ['current' => LikeVisitorModeration::status($blogId, $visitor)];
        }

        $start = (string)$this->Post->get('start_at');
        $end = (string)$this->Post->get('end_at');
        if ($op === 'preview_undo') {
            return LikeVisitorUndo::preview($blogId, $visitor, $start, $end);
        }
        if ($op === 'undo') {
            $entryIds = json_decode((string)$this->Post->get('entry_ids'), true);
            if (!is_array($entryIds) || !$entryIds || array_keys($entryIds) !== range(0, count($entryIds) - 1)) {
                throw new \RuntimeException('取り消す記事を選んでください。');
            }
            return LikeVisitorUndo::execute($blogId, $visitor, $start, $end, (string)$this->Post->get('token'), $entryIds);
        }
        throw new \RuntimeException('訪問者管理の操作を選んでください。');
    }
}
