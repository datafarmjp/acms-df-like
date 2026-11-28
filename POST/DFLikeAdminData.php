<?php

namespace Acms\Plugins\DF_Like\POST;

use ACMS_POST;
use Acms\Plugins\DF_Like\Services\LikeAdminAccess;
use Acms\Plugins\DF_Like\Services\LikeRepository;
use Acms\Services\Facades\Common;

class DFLikeAdminData extends ACMS_POST
{
    public $isCacheDelete = false;

    public function post()
    {
        try {
            if (!LikeAdminAccess::canManage(BID)) {
                throw new \RuntimeException('いいね解析を確認する権限がありません。');
            }

            $filters = LikeRepository::filtersFromInput(
                (string)$this->Post->get('start_date'),
                (string)$this->Post->get('end_date'),
                LikeRepository::analyticsScope(BID),
                BID,
                (string)$this->Post->get('keyword')
            );
            $filters = LikeAdminAccess::historyFilters($filters, (string)$this->Post->get('history_visitor'), (string)$this->Post->get('history_blog_id'));
            $filters['admin_visitor_controls'] = true;

            Common::responseJson([
                'status' => 'success',
                'data' => LikeRepository::adminData(
                    (int)$this->Post->get('limit') ?: 50,
                    $filters,
                    (int)$this->Post->get('history_page') ?: 1,
                    (int)$this->Post->get('history_per_page') ?: 50
                ),
                'hook_enabled' => defined('HOOK_ENABLE') && (bool)HOOK_ENABLE,
            ]);
        } catch (\Throwable $e) {
            Common::responseJson(['status' => 'failure', 'message' => $e->getMessage()]);
        }
    }
}
