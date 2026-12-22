<?php
declare(strict_types=1);

use StaticMate\OsjPublishing;
use StaticMate\Problem;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Read-only smoke check against the actual OSJ static export. Does not create drafts,
 * approvals, private state, public files, or execute any publication.
 */
try {
    $category = 'build-diary';
    foreach (array_slice($argv, 1) as $arg) {
        if (preg_match('~^--category=([a-z][a-z0-9-]*(?:/[a-z][a-z0-9-]*){0,2})$~D', $arg, $match) !== 1) {
            throw new Problem('Usage: php bin/osj-dry-run.php [--category=build-diary]');
        }
        $category = $match[1];
    }
    $configPath = getenv('STATICMATE_CONFIG') ?: dirname(__DIR__) . '/config.json';
    $settings = json_decode((string) @file_get_contents($configPath), true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($settings) || !is_string($settings['site_root'] ?? null)
        || !is_string($settings['state_dir'] ?? null) || !is_string($settings['site_url'] ?? null)) {
        throw new Problem('StaticMate configuration is incomplete.');
    }
    $root = realpath($settings['site_root']);
    $state = realpath($settings['state_dir']);
    if ($root === false || $state === false) {
        throw new Problem('Site root or state directory is missing.');
    }
    $siteJson = @file_get_contents($state . '/site.json');
    if (!is_string($siteJson)) {
        throw new Problem('Site policy is missing.');
    }
    $site = json_decode($siteJson, true, flags: JSON_THROW_ON_ERROR);
    $planner = new OsjPublishing($root, (string) $settings['site_url'],
        (string) ($settings['osj_template_article'] ?? 'notes-opinions/what-i-want-old-stack-journal-to-be/index.html'),
        (string) ($settings['osj_timezone'] ?? 'Pacific/Auckland'));
    $articlePath = "$category/staticmate-dry-run-safety-check/index.html";
    if (file_exists("$root/$articlePath")) {
        throw new Problem('Dry-run article path already exists; refusing to overwrite it.');
    }
    $article = $planner->render($articlePath, 'StaticMate dry-run check',
        '<p>A read-only rehearsal. This article will not be published.</p>');
    $plan = $planner->plan($articlePath, $article);
    $total = strlen($article);
    $approval = $total;
    $missing = [];
    $tooLarge = [];
    $unwritable = [];
    $parentWritable = static function (string $root, string $path): bool {
        $dir = dirname("$root/$path");
        while (!is_dir($dir) && $dir !== $root && $dir !== dirname($dir)) {
            $dir = dirname($dir);
        }
        return is_dir($dir) && is_writable($dir);
    };
    $maxFile = (int) ($settings['max_file_bytes'] ?? 262144);
    foreach ($plan['replacements'] as $replacement) {
        $path = $replacement['path'];
        if (!$parentWritable($root, $path)) {
            $unwritable[] = $path;
        }
        if (!in_array($path, $site['editableFiles'] ?? [], true)
            && !(($settings['osj_manage_pagination'] ?? false) === true
                && OsjPublishing::paginationAllowed($path, $site['editableFiles'] ?? []))) {
            $missing[] = $path;
        }
        $before = @file_get_contents("$root/$path");
        if (!is_string($before) || !hash_equals(hash('sha256', $before), $replacement['expectedSha256'])) {
            throw new Problem("Source file changed during dry-run: $path");
        }
        if (strlen($replacement['content']) > $maxFile) {
            $tooLarge[] = $path;
        }
        $total += strlen($before) + strlen($replacement['content']);
        $approval += strlen($before) + strlen($replacement['content']);
    }
    foreach ($plan['newFiles'] as $path => $content) {
        if (!OsjPublishing::paginationAllowed($path, $site['editableFiles'] ?? [])) {
            $missing[] = $path;
        }
        if (!$parentWritable($root, $path)) {
            $unwritable[] = $path;
        }
        if (file_exists("$root/$path")) {
            throw new Problem("Proposed new archive page already exists: $path");
        }
        if (strlen($content) > $maxFile) {
            $tooLarge[] = $path;
        }
        $total += strlen($content);
        $approval += strlen($content);
    }
    if (!$parentWritable($root, $articlePath)) {
        $unwritable[] = $articlePath;
    }
    $paths = 1 + count($plan['replacements']) + count($plan['newFiles']);
    $maxReplacements = (int) ($settings['max_replacements'] ?? 32);
    $maxPublication = (int) ($settings['max_publication_bytes'] ?? 2097152);
    $maxApproval = (int) ($settings['max_approval_bytes'] ?? 33554432);
    $tooMany = count($plan['replacements']) + count($plan['newFiles']) > $maxReplacements;
    echo 'OSJ dry-run category: ' . $category . PHP_EOL;
    echo 'Article: ' . $articlePath . PHP_EOL;
    echo 'Frozen file count (without images): ' . $paths . PHP_EOL;
    echo 'Existing replacement files: ' . count($plan['replacements']) . PHP_EOL;
    echo 'New pagination files: ' . count($plan['newFiles']) . PHP_EOL;
    echo 'Publication bytes: ' . $total . ' / ' . $maxPublication . PHP_EOL;
    echo 'Approval bytes: ' . $approval . ' / ' . $maxApproval . PHP_EOL;
    echo 'Missing editable allowlist entries: ' . count($missing) . PHP_EOL;
    foreach ($missing as $path) {
        echo '  ADD: ' . $path . PHP_EOL;
    }
    foreach ($tooLarge as $path) {
        echo '  OVERSIZED FILE: ' . $path . PHP_EOL;
    }
    foreach ($unwritable as $path) {
        echo '  NO DIRECTORY WRITE ACCESS: ' . $path . PHP_EOL;
    }
    echo 'Changes written: NONE' . PHP_EOL;
    if ($tooMany || $total > $maxPublication || $approval > $maxApproval
        || $missing !== [] || $tooLarge !== [] || $unwritable !== []) {
        fwrite(STDERR, 'OSJ dry-run is NOT ready to publish; resolve the reported constraints.' . PHP_EOL);
        exit(1);
    }
    echo 'PASS: Generated OSJ publication fits the configured limits and allowlist.' . PHP_EOL;
} catch (Problem | JsonException $error) {
    fwrite(STDERR, 'OSJ dry-run failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
