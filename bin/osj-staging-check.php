<?php
declare(strict_types=1);

use StaticMate\OsjPublishing;
use StaticMate\Problem;
use StaticMate\Site;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Exercise a complete OSJ publication and rollback on an isolated, temporary copy
 * of the live export. It never passes the production site root to a writable Site.
 *
 * Uses Site::executeRequest directly ONLY on the private disposable fixture.
 * The actual production approval system is never invoked or bypassed.
 */
function ensure(bool $condition, string $message): void
{
    if (!$condition) {
        throw new Problem($message);
    }
}

function removeFixture(string $root): void
{
    if (!is_dir($root) || is_link($root)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $entry) {
        $path = $entry->getPathname();
        if ($entry->isDir() && !$entry->isLink()) {
            if (!rmdir($path)) {
                throw new Problem('Unable to clean up a temporary staging directory.');
            }
        } elseif (!unlink($path)) {
            throw new Problem('Unable to clean up a temporary staging file.');
        }
    }
    if (!rmdir($root)) {
        throw new Problem('Unable to remove the temporary staging root.');
    }
}

$fixture = null;
try {
    $category = 'build-diary';
    foreach (array_slice($argv, 1) as $arg) {
        if (preg_match('~^--category=([a-z][a-z0-9-]*(?:/[a-z][a-z0-9-]*){0,2})$~D', $arg, $match) !== 1) {
            throw new Problem('Usage: php bin/osj-staging-check.php [--category=build-diary]');
        }
        $category = $match[1];
    }
    $settingsPath = getenv('STATICMATE_CONFIG') ?: dirname(__DIR__) . '/config.json';
    $rawSettings = @file_get_contents($settingsPath);
    ensure(is_string($rawSettings), 'Cannot read the production StaticMate configuration.');
    $settings = json_decode($rawSettings, true, flags: JSON_THROW_ON_ERROR);
    ensure(is_array($settings) && is_string($settings['site_root'] ?? null)
        && is_string($settings['state_dir'] ?? null)
        && is_string($settings['site_url'] ?? null), 'Production settings are incomplete.');

    $liveRoot = realpath($settings['site_root']);
    $liveState = realpath($settings['state_dir']);
    ensure(is_string($liveRoot) && is_string($liveState)
        && $liveRoot !== $liveState && $liveRoot !== '/', 'Invalid live site or private state directory.');
    $liveRoot = str_replace(DIRECTORY_SEPARATOR, '/', $liveRoot);
    $liveState = str_replace(DIRECTORY_SEPARATOR, '/', $liveState);
    $siteJson = @file_get_contents($liveState . '/site.json');
    ensure(is_string($siteJson), 'Unable to read the current site policy.');
    $policy = json_decode($siteJson, true, flags: JSON_THROW_ON_ERROR);
    ensure(is_array($policy), 'Invalid site policy.');

    $templatePath = (string) ($settings['osj_template_article']
        ?? 'notes-opinions/what-i-want-old-stack-journal-to-be/index.html');
    ensure(preg_match('~^(?:[a-z][a-z0-9-]*/)+index\.html$~D', $templatePath) === 1,
        'Unexpected OSJ template article path.');
    $articlePath = $category . '/staticmate-isolated-rehearsal/index.html';
    ensure(!file_exists($liveRoot . '/' . $articlePath), 'Test article path already exists on the live site.');

    $planner = new OsjPublishing($liveRoot, $settings['site_url'], $templatePath,
        (string) ($settings['osj_timezone'] ?? 'Pacific/Auckland'));
    $markdown = 'A test article for the isolated publishing rehearsal.' . "\n\n"
        . 'The **real website** must not be modified by this test.';
    $title = 'StaticMate isolated staging rehearsal';
    $body = '<p>A test article for the isolated publishing rehearsal.</p>'
        . '<p>The <strong>real website</strong> must not be modified by this test.</p>';
    $article = $planner->render($articlePath, $title, $body);
    $plan = $planner->plan($articlePath, $article);

    $sourcePaths = [$templatePath => true];
    foreach ($plan['replacements'] as $replacement) {
        $sourcePaths[$replacement['path']] = true;
    }
    // Copy every source listing page, not only changed pages. The planner must
    // discover the same pagination boundaries inside the disposable fixture.
    $primary = explode('/', $category)[0];
    foreach (array_unique(['', $primary, $category]) as $base) {
        for ($number = 1; $number <= 30; ++$number) {
            $path = ($base === '' ? '' : $base . '/')
                . ($number === 1 ? 'index.html' : "page/$number/index.html");
            if (is_file($liveRoot . '/' . $path)) {
                $sourcePaths[$path] = true;
            }
        }
    }

    $fixture = sys_get_temp_dir() . '/staticmate-osj-stage-' . bin2hex(random_bytes(12));
    ensure(!file_exists($fixture), 'Temporary fixture unexpectedly exists.');
    ensure(mkdir($fixture, 0700), 'Unable to create isolated staging fixture.');
    $stageRoot = $fixture . '/site';
    $stageState = $fixture . '/state';
    ensure(mkdir($stageRoot, 0755) && mkdir($stageState, 0700), 'Cannot create isolated staging directories.');
    $original = [];
    foreach (array_keys($sourcePaths) as $path) {
        ensure(preg_match('~^(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.(?:html|xml|json)$~D', $path) === 1,
            'Unexpected source path in staging plan.');
        $from = $liveRoot . '/' . $path;
        $resolved = realpath($from);
        $resolved = is_string($resolved) ? str_replace(DIRECTORY_SEPARATOR, '/', $resolved) : $resolved;
        ensure(is_string($resolved) && str_starts_with($resolved, $liveRoot . '/')
            && is_file($resolved) && !is_link($from) && (lstat($resolved)['nlink'] ?? 0) === 1,
            'Unsafe or missing staging source: ' . $path);
        $parent = dirname($stageRoot . '/' . $path);
        if (!is_dir($parent)) {
            ensure(mkdir($parent, 0755, true), 'Unable to make staging folder for ' . $path);
        }
        ensure(copy($resolved, $stageRoot . '/' . $path), 'Unable to copy staging source: ' . $path);
        $original[$path] = hash_file('sha256', $stageRoot . '/' . $path);
    }

    // Explicitly filter production configuration: no OAuth keys, token, service URL,
    // password hash or application secrets are needed in this isolated test.
    $isolation = [
        'site_root' => $stageRoot,
        'state_dir' => $stageState,
        'site_url' => $settings['site_url'],
        'site_profile' => 'osj',
        'osj_template_article' => $templatePath,
        'osj_timezone' => $settings['osj_timezone'] ?? 'Pacific/Auckland',
    ];
    foreach (['max_replacements', 'max_file_bytes', 'max_publication_bytes',
        'max_approval_bytes', 'approval_request_ttl'] as $limit) {
        if (isset($settings[$limit])) {
            $isolation[$limit] = $settings[$limit];
        }
    }

    $testSite = new Site($isolation);
    $editable = array_column($plan['replacements'], 'path');
    $testSite->configureSite(articleDirectory: '', editableFiles: $editable);
    $draft = $testSite->createPreview($articlePath, $title, $markdown);
    $rendered = $testSite->preview($draft['id'])['files'][0]['after'];
    ensure(str_contains($rendered, '<header class="site-header">')
        && str_contains($rendered, '<footer class="site-footer">')
        && str_contains($rendered, 'Page hits: 0')
        && str_contains($rendered, 'Page loaded in: 0.000s'),
        'Generated OSJ article has missing theme or incorrect counters.');

    $request = $testSite->requestPublication($draft['id'], $draft['revision']);
    ensure(!file_exists($stageRoot . '/' . $articlePath),
        'Publication request modified staging before approval.');
    foreach ($original as $path => $sha) {
        ensure(hash_equals($sha, hash_file('sha256', $stageRoot . '/' . $path)),
            'A staging source changed before approval: ' . $path);
    }
    $expectedFiles = 1 + count($plan['replacements']) + count($plan['newFiles']);
    ensure(count($request['paths']) === $expectedFiles, 'Unexpected frozen file count.');
    // Direct execution is safe here because Site points ONLY to $stageRoot and
    // $stageState. Production still requires independent browser approval.
    $done = $testSite->executeRequest($request['requestId']);
    ensure(($done['publicationId'] ?? '') === $draft['id'], 'Publication ID mismatch.');
    ensure(file_get_contents($stageRoot . '/' . $articlePath) === $rendered,
        'Staging article was not published correctly.');
    foreach ($plan['newFiles'] as $path => $content) {
        ensure(file_exists($stageRoot . '/' . $path), 'Staging archive page was not created: ' . $path);
    }
    foreach (['index.html', $primary . '/index.html'] as $listing) {
        ensure(str_contains(file_get_contents($stageRoot . '/' . $listing),
            '/staticmate-isolated-rehearsal/'), 'Staging archive did not include new article: ' . $listing);
    }
    $feed = file_get_contents($stageRoot . '/feed/index.xml');
    $sitemap = file_get_contents($stageRoot . '/wp-sitemap-posts-post-1.xml');
    $index = json_decode(file_get_contents($stageRoot . '/assets/data/osj-search-index-v1.json'),
        true, flags: JSON_THROW_ON_ERROR);
    $xml = new DOMDocument();
    ensure(@$xml->loadXML($feed, LIBXML_NONET), 'Staging RSS is invalid XML.');
    ensure(@$xml->loadXML($sitemap, LIBXML_NONET), 'Staging sitemap is invalid XML.');
    ensure(str_contains($feed, 'staticmate-isolated-rehearsal/')
        && str_contains($sitemap, 'staticmate-isolated-rehearsal/')
        && ($index['articles'][0]['url'] ?? '') === '/' . $category . '/staticmate-isolated-rehearsal/',
        'RSS, sitemap or search index did not include new article.');

    $undo = $testSite->requestRollback($draft['id']);
    $testSite->executeRequest($undo['requestId']);
    ensure(!file_exists($stageRoot . '/' . $articlePath), 'Staging rollback retained the article.');
    foreach ($plan['newFiles'] as $path => $content) {
        ensure(!file_exists($stageRoot . '/' . $path), 'Staging rollback retained a new archive page: ' . $path);
    }
    foreach ($original as $path => $sha) {
        ensure(hash_equals($sha, hash_file('sha256', $stageRoot . '/' . $path)),
            'Staging rollback did not restore the original bytes: ' . $path);
    }
    ensure(!file_exists($liveRoot . '/' . $articlePath), 'Unexpected live article exists.');
    echo 'PASS OSJ isolated real-export publication and rollback: ' . $category . PHP_EOL;
    echo 'Files included in frozen publication: ' . $expectedFiles . PHP_EOL;
    echo 'New pagination files in plan: ' . count($plan['newFiles']) . PHP_EOL;
    echo 'Original staging files restored byte-for-byte: ' . count($original) . PHP_EOL;
    echo 'Live site writes: NONE' . PHP_EOL;
} catch (Problem | JsonException $exception) {
    fwrite(STDERR, 'OSJ isolated staging check failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
} finally {
    if (is_string($fixture)) {
        removeFixture($fixture);
    }
}
