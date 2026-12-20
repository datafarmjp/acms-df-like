<?php

declare(strict_types=1);

namespace Acms\Plugins\DF_Like\Tools;

use PDO;
use RuntimeException;

/**
 * Offline maintenance only. Do not call from install, update, repair or a web request.
 * MySQL commits DDL per table. Work exclusively on a disposable, quiescent clone.
 */
final class LikeCollation
{
    private const TARGET = 'utf8mb4_unicode_ci';
    private const SOURCE = 'utf8mb4_0900_ai_ci';
    private const KEYS = [
        'df_like' => 'like_id',
        'df_like_log' => 'log_id',
        'df_like_visitor_state' => 'blog_id, BINARY visitor_hash',
        'df_like_moderation_log' => 'event_id',
        'df_like_moderation_setting' => 'blog_id',
        'df_like_error_log' => 'error_id',
    ];

    public function __construct(private PDO $db, private string $prefix)
    {
        if (!preg_match('/\A[A-Za-z0-9_]*\z/', $prefix) || strlen($prefix . 'df_like_moderation_setting') > 64) {
            throw new RuntimeException('テーブル接頭辞を確認してください。');
        }
    }

    /** @return array<string,array{collations:array,rows:int,hash:string,columns:array}> */
    public function inspect(): array
    {
        $result = [];
        foreach (self::KEYS as $suffix => $order) {
            $name = $this->prefix . $suffix;
            $meta = $this->db->prepare("SELECT TABLE_COLLATION FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND TABLE_TYPE = 'BASE TABLE' AND ENGINE = 'InnoDB'");
            $meta->execute([$name]);
            $default = $meta->fetchColumn();
            $meta->closeCursor();
            if (!$default) {
                throw new RuntimeException("$name が見つからないか InnoDB 以外です。");
            }
            $columns = $this->db->query("SHOW FULL COLUMNS FROM `$name`")->fetchAll(PDO::FETCH_ASSOC);
            $collations = [$default];
            $shape = [];
            foreach ($columns as $column) {
                if ($column['Collation'] !== null) {
                    $collations[] = $column['Collation'];
                }
                unset($column['Collation'], $column['Privileges']);
                $shape[] = $column;
            }
            // No row values leave this process. Binary order is stable across collations.
            $rows = 0;
            $hash = hash_init('sha256');
            $query = $this->db->query("SELECT * FROM `$name` ORDER BY $order");
            while (($values = $query->fetch(PDO::FETCH_NUM)) !== false) {
                hash_update($hash, serialize($values));
                ++$rows;
            }
            $query->closeCursor();
            $result[$name] = [
                'collations' => array_values(array_unique($collations)),
                'rows' => $rows,
                'hash' => hash_final($hash),
                'columns' => $shape,
            ];
        }
        return $result;
    }

    public function plan(array $tables): array
    {
        $todo = [];
        $collations = [];
        foreach ($tables as $name => $table) {
            $collations = array_unique(array_merge($collations, $table['collations']));
            if (array_diff($table['collations'], [self::SOURCE, self::TARGET, 'utf8mb4_general_ci'])) {
                throw new RuntimeException("$name に想定外の照合順序があります。手動で確認してください。");
            }
            if (in_array(self::SOURCE, $table['collations'], true)) {
                $todo[] = $name;
            }
        }
        // Even with no 0900 left, a partial repair may break the like/history JOIN.
        if (in_array('utf8mb4_general_ci', $collations, true) && count($collations) > 1) {
            throw new RuntimeException('utf8mb4_general_ci と他の照合順序が混在しています。いいねと履歴の結合を確認してください。');
        }
        if (!$todo) {
            return [];
        }
        $target = self::TARGET;
        $likes = $this->prefix . 'df_like';
        $checks = [
            'いいねの一意キー' => "SELECT 1 FROM `$likes`
                GROUP BY like_object_type COLLATE $target, like_object_id COLLATE $target, like_visitor_hash COLLATE $target
                HAVING COUNT(*) > 1",
            '訪問者の主キー' => "SELECT 1 FROM `{$likes}_visitor_state`
                GROUP BY blog_id, visitor_hash COLLATE $target HAVING COUNT(*) > 1",
            // A distinct visitor can mask an object ID collision in the unique index.
            // Check the full history as well as active likes. Treat aliases conservatively.
            'いいねと履歴の対象ID' => "SELECT 1 FROM (
                SELECT like_object_type COLLATE $target AS kind, like_object_id COLLATE $target AS object_id FROM `$likes`
                UNION ALL
                SELECT log_object_type COLLATE $target, log_object_id COLLATE $target FROM `{$likes}_log`
            ) AS objects GROUP BY kind, object_id
            HAVING COUNT(DISTINCT BINARY kind, BINARY object_id) > 1",
        ];
        foreach ($checks as $label => $sql) {
            $count = (int) $this->db->query("SELECT COUNT(*) FROM ($sql) AS conflicts")->fetchColumn();
            if ($count > 0) {
                throw new RuntimeException("$label に変換後の衝突候補が $count 組あります。変換を中止します。");
            }
        }
        return $todo;
    }

    public function convertCopy(string $database): array
    {
        if ($database === '' || $database !== $this->db->query('SELECT DATABASE()')->fetchColumn()) {
            throw new RuntimeException('指定した複製DBと接続先が一致しません。');
        }
        $before = $this->inspect();
        $todo = $this->plan($before);
        if (!$todo) {
            return $before;
        }
        foreach ($todo as $table) {
            $this->db->exec("ALTER TABLE `$table` CONVERT TO CHARACTER SET utf8mb4 COLLATE " . self::TARGET);
        }
        $after = $this->inspect();
        foreach ($before as $name => $table) {
            $table['collations'] = [self::TARGET];
            if ($after[$name] !== $table) {
                throw new RuntimeException("$name の定義またはデータが一致しません。複製DBを作り直してください。");
            }
        }
        return $after;
    }
}
