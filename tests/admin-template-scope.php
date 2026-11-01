<?php

/** Standalone admin template regression. No CMS boot, real database, or network. */
namespace Acms\Services\Common {
    class InjectTemplate
    {
        public array $templates = [];
        private static ?self $instance = null;

        public static function singleton(): self
        {
            return self::$instance ??= new self();
        }

        public function add(string $type, string $path): void
        {
            $this->templates[$type][] = $path;
        }
    }
}

namespace Acms\Plugins\DF_Like\Services {
    class LikeErrorLogger
    {
        public static array $events = [];
        public static function log(...$event): void { self::$events[] = $event; }
    }
}

namespace {
    use Acms\Plugins\DF_Like\ServiceProvider;
    use Acms\Plugins\DF_Like\Services\LikeErrorLogger;
    use Acms\Services\Common\InjectTemplate;

    class ACMS_App {}

    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    if (($argv[1] ?? '') !== '--case') {
        $pages = ['undefined', 'public', 'top', 'entry_index', 'entry_editor', 'app_other', 'app_df-like'];
        foreach ($pages as $page) {
            foreach (['none', 'managed', 'unmanaged'] as $legacy) {
                $command = array_map('escapeshellarg', [PHP_BINARY, __FILE__, '--case', $page, $legacy]);
                passthru(implode(' ', $command), $status);
                check($status === 0, "Admin template scope failed: {$page}/{$legacy}");
            }
        }
        echo "PASS 21 admin template scope cases\n";
        exit(0);
    }

    $page = $argv[2];
    $legacy = $argv[3];
    if ($page !== 'undefined') {
        define('ADMIN', $page === 'public' ? false : $page);
    }
    define('PLUGIN_DIR', '/extension/plugins/');

    $fixtureRoot = sys_get_temp_dir() . '/df-like-admin-scope-' . bin2hex(random_bytes(8));
    $legacyDir = $fixtureRoot . '/themes/system/admin/app';
    check(mkdir($legacyDir, 0700, true), 'Temporary fixture directory can be created');
    define('SCRIPT_DIR', $fixtureRoot . '/');

    register_shutdown_function(static function () use ($fixtureRoot, $legacyDir): void {
        foreach (glob($legacyDir . '/*') ?: [] as $path) {
            unlink($path);
        }
        foreach ([$legacyDir, dirname($legacyDir), dirname($legacyDir, 2), dirname($legacyDir, 3), $fixtureRoot] as $path) {
            rmdir($path);
        }
    });

    $legacyPath = $legacyDir . '/df-like.html';
    $legacyContent = $legacy === 'managed'
        ? '<!-- DF_Like managed admin app template -->old settings'
        : '<p>Site-specific settings template</p>';
    if ($legacy !== 'none') {
        check(file_put_contents($legacyPath, $legacyContent) !== false, 'Legacy fixture can be written');
    }

    require dirname(__DIR__) . '/ServiceProvider.php';
    $method = new \ReflectionMethod(ServiceProvider::class, 'injectAdminTemplate');
    $method->invoke(new ServiceProvider());

    $ownsPage = $page === 'app_df-like';
    $usesPluginSettings = $ownsPage && $legacy !== 'unmanaged';
    $main = [PLUGIN_DIR . 'DF_Like/template/admin/entry/index-asset.html'];
    if ($usesPluginSettings) {
        $main[] = PLUGIN_DIR . 'DF_Like/template/admin/app/df-like.html';
    }
    $expected = [
        'admin-main' => $main,
        'admin-entry-field' => [PLUGIN_DIR . 'DF_Like/template/admin/entry/field.html'],
    ];
    if ($usesPluginSettings) {
        $expected['admin-topicpath'] = [PLUGIN_DIR . 'DF_Like/template/admin/topicpath/df-like.html'];
    }
    check(InjectTemplate::singleton()->templates === $expected,
        "{$page}/{$legacy}: settings only belong to the DFいいね page; entry extensions remain available");

    $backups = glob($legacyPath . '.df-like-backup-*') ?: [];
    if ($ownsPage && $legacy === 'managed') {
        check(!is_file($legacyPath) && count($backups) === 1,
            'Managed legacy template is archived on the DFいいね page');
        check(file_get_contents($backups[0]) === $legacyContent, 'Archived template preserves its original content');
    } else {
        check($backups === [], "{$page}/{$legacy}: no unrelated legacy migration occurs");
        check(is_file($legacyPath) === ($legacy !== 'none'), 'Legacy template existence is preserved');
        if ($legacy !== 'none') {
            check(file_get_contents($legacyPath) === $legacyContent, 'Legacy template content is preserved');
        }
    }
    check(count(LikeErrorLogger::$events) === ($ownsPage && $legacy === 'unmanaged' ? 1 : 0),
        'Unmanaged legacy templates are diagnosed only on the DFいいね page');
    echo "PASS admin template scope {$page}/{$legacy}\n";
}
