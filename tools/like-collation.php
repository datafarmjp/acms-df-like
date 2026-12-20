<?php

declare(strict_types=1);

use Acms\Plugins\DF_Like\Tools\LikeCollation;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/LikeCollation.php';

$usage = "php tools/like-collation.php [--prefix=acms_] [--apply-to-copy=複製DB名]\n"
    . "環境変数 DF_LIKE_DSN、DF_LIKE_USER、DF_LIKE_PASSWORD を利用。既定は診断だけです。\n";
$prefix = 'acms_';
$apply = null;
$seen = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help') {
        echo $usage;
        exit(0);
    }
    if (!preg_match('/^--(prefix|apply-to-copy)=(.*)$/D', $arg, $match) || isset($seen[$match[1]])) {
        fwrite(STDERR, $usage);
        exit(2);
    }
    $seen[$match[1]] = true;
    if ($match[1] === 'prefix') {
        $prefix = $match[2];
    } else {
        $apply = $match[2];
    }
}
$dsn = (string) getenv('DF_LIKE_DSN');
if (!str_starts_with($dsn, 'mysql:') || !preg_match('/(?:^mysql:|;)dbname=[^;]+(?:;|$)/i', $dsn)) {
    fwrite(STDERR, $usage);
    exit(2);
}
try {
    $pdo = new PDO($dsn, (string) getenv('DF_LIKE_USER'), (string) getenv('DF_LIKE_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        (PHP_VERSION_ID >= 80400 ? Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY) => false,
        (PHP_VERSION_ID >= 80400 ? Pdo\Mysql::ATTR_MULTI_STATEMENTS : PDO::MYSQL_ATTR_MULTI_STATEMENTS) => false,
    ]);
    $pdo->exec('SET NAMES utf8mb4');
    $tool = new LikeCollation($pdo, $prefix);
    $data = $apply === null ? $tool->inspect() : $tool->convertCopy($apply);
    foreach ($data as $name => $meta) {
        echo $name, '  ', $meta['rows'], ' rows  ', implode(', ', $meta['collations']), PHP_EOL;
    }
    $plan = $tool->plan($data);
    echo ($apply === null ? '診断のみ。' : '複製DBの照合完了。'), '変換対象 ', count($plan), " 表\n";
} catch (Throwable $e) {
    $error = $e instanceof PDOException ? 'DBエラー SQLSTATE ' . $e->getCode() : $e->getMessage();
    fwrite(STDERR, $error . PHP_EOL);
    if ($apply !== null) {
        fwrite(STDERR, "DDL実行後はロールバックできません。失敗した複製DBを移行に使用しないでください。\n");
    }
    exit(1);
}
