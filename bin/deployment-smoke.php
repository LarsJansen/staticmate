<?php
declare(strict_types=1);

use Composer\InstalledVersions;
use League\CommonMark\CommonMarkConverter;
use StaticMate\Site;

$localFpm = PHP_SAPI === 'fpm-fcgi' && ($_SERVER['STATICMATE_LOCAL_SMOKE'] ?? '') === '1'
    && !isset($_SERVER['REMOTE_ADDR']) && !isset($_SERVER['HTTP_HOST']);
if (PHP_SAPI !== 'cli' && !$localFpm) {
    http_response_code(404);
    exit;
}

umask(0077);
ini_set('display_errors', '0');
if ($localFpm) {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
}

$step = 'load Composer and CommonMark';
try {
    require dirname(__DIR__) . '/vendor/autoload.php';
    if (!InstalledVersions::isInstalled('league/commonmark') || !class_exists(CommonMarkConverter::class)) {
        throw new RuntimeException('CommonMark dependency is unavailable.');
    }

    $step = 'create an isolated test site and state directory';
    $scratch = sys_get_temp_dir() . '/staticmate-smoke-' . bin2hex(random_bytes(16));
    if (!mkdir($scratch, 0700)) {
        throw new RuntimeException('Cannot create the temporary workspace.');
    }
    try {
        $root = "$scratch/site";
        $state = "$scratch/state";
        if (!mkdir($root, 0700) || !mkdir($state, 0700)) {
            throw new RuntimeException('Cannot create the test directories.');
        }
        $site = new Site(['site_root' => $root, 'state_dir' => $state]);
        $site->configureSite(template: '<!doctype html><html><head><title>{{title}}</title></head>'
            . '<body><main id="article">{{content}}</main></body></html>');

        $step = 'render a Markdown preview with the standard article template';
        $path = 'articles/smoke-test/index.html';
        $title = 'Smoke test & preview';
        $markdown = "**Rendered Markdown**\n\n- Preview item\n\n[Jump](#details)\n\n<script>alert(1)</script>";
        $preview = $site->createPreview($path, $title, $markdown);
        $html = $site->preview($preview['id'])['files'][0]['after'];

        $step = 'verify rendered HTML and the untouched test site';
        foreach (['<title>Smoke test &amp; preview</title>', '<main id="article"><p><strong>Rendered Markdown</strong></p>',
            '<li>Preview item</li>', '<a href="#details">Jump</a>'] as $expected) {
            if (!str_contains($html, $expected)) {
                throw new RuntimeException('Unexpected article HTML.');
            }
        }
        if (str_contains($html, '<script>') || scandir($root) !== ['.', '..']) {
            throw new RuntimeException('The preview retained raw HTML or wrote to the test site.');
        }
    } finally {
        $tree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($scratch, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($tree as $entry) {
            $path = $entry->getPathname();
            $removed = $entry->isDir() && !$entry->isLink() ? rmdir($path) : unlink($path);
            if (!$removed) {
                throw new RuntimeException('Could not remove the temporary workspace.');
            }
        }
        if (!rmdir($scratch)) {
            throw new RuntimeException('Could not remove the temporary workspace.');
        }
    }
    echo "StaticMate Markdown preview smoke test passed.\n";
} catch (Throwable) {
    $message = "StaticMate deployment smoke test failed during: $step.\n";
    if ($localFpm) {
        http_response_code(500);
        echo $message;
    } else {
        fwrite(STDERR, $message);
    }
    exit(1);
}
