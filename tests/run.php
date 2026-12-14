<?php
declare(strict_types=1);

namespace StaticMate;

use Nyholm\Psr7\ServerRequest;

// Fail exactly one actual replacement, after an earlier file was applied.
function rename(string $from, string $to): bool
{
    if (str_replace('\\', '/', (string) ($GLOBALS['failApprovalStateAfterCommit'] ?? '')) === str_replace('\\', '/', $to)
        && is_file($GLOBALS['committedPublicationState'] ?? '')) {
        $GLOBALS['failApprovalStateAfterCommit'] = null;
        return false;
    }
    if (($GLOBALS['failRename'] ?? null) === basename($to)) {
        $GLOBALS['failRename'] = null;
        $GLOBALS['sawAppliedArticle'] = is_file($GLOBALS['articleBeforeFailure']);
        $GLOBALS['sawImageBeforeFailure'] = isset($GLOBALS['imageBeforeFailure'])
            && is_file($GLOBALS['imageBeforeFailure']);
        return false;
    }
    // Production is Linux, where rename atomically replaces an existing file.
    // Windows does not, so the test shim emulates that behavior after the
    // deliberate failure hook above has had its chance to observe the state.
    if (PHP_OS_FAMILY === 'Windows' && is_file($to) && !\unlink($to)) {
        return false;
    }
    return \rename($from, $to);
}

function link(string $target, string $link): bool
{
    if (($GLOBALS['failLink'] ?? null) === basename($link)) {
        $GLOBALS['failLink'] = null;
        $GLOBALS['sawImageBeforeFailure'] = isset($GLOBALS['imageBeforeFailure'])
            && is_file($GLOBALS['imageBeforeFailure']);
        return false;
    }
    // Windows development environments may not grant hard-link privileges.
    // Linux CI still exercises the real atomic hard-link installation.
    return PHP_OS_FAMILY === 'Windows' ? \copy($target, $link) : \link($target, $link);
}

function mkdir(string $directory, int $mode = 0777): bool
{
    if (($GLOBALS['captureBeforeMkdir'] ?? null) === $directory) {
        $GLOBALS['capturedJournal'] = file_get_contents($GLOBALS['pendingPath']);
        $GLOBALS['captureBeforeMkdir'] = null;
        return false;
    }
    return \mkdir($directory, $mode);
}

function rmdir(string $directory): bool
{
    if (($GLOBALS['failRmdir'] ?? null) === $directory) {
        $GLOBALS['failRmdir'] = null;
        return false;
    }
    return \rmdir($directory);
}

function curl_setopt_array(\CurlHandle $handle, array $options): bool
{
    return ($GLOBALS['rejectImageCurlOptions'] ?? false) ? false : \curl_setopt_array($handle, $options);
}

function curl_exec(\CurlHandle $handle): string|bool
{
    if ($GLOBALS['rejectImageCurlOptions'] ?? false) {
        throw new \LogicException('The downloader must stop before sending a request.');
    }
    return \curl_exec($handle);
}

function check(bool $value, string $message): void
{
    if (!$value) {
        throw new \RuntimeException($message);
    }
}

function rejected(callable $action, string $fragment): void
{
    try {
        $action();
    } catch (Problem $e) {
        check(str_contains($e->getMessage(), $fragment), $e->getMessage());
        return;
    }
    throw new \RuntimeException("Expected rejection: $fragment");
}

function publishApproved(Site $site, string $id, string $revision, array $replacements = [], array $imageIds = []): array
{
    $request = $site->requestPublication($id, $revision, $imageIds, $replacements);
    return $site->executeRequest($request['requestId']);
}

function rollbackApproved(Site $site, string $publicationId): array
{
    $request = $site->requestRollback($publicationId);
    return $site->executeRequest($request['requestId']);
}

function fixture(string $name, string $directory): void
{
    mkdir($directory);
    foreach (new \FilesystemIterator(__DIR__ . "/fixtures/$name") as $file) {
        if ($file->isDir()) {
            fixture("$name/" . $file->getFilename(), "$directory/" . $file->getFilename());
        } else {
            copy($file->getPathname(), "$directory/" . $file->getFilename());
        }
    }
}

if (!is_file(dirname(__DIR__) . '/src/App.php')) {
    fwrite(STDERR, "FAIL: StaticMate has no HTTP or publishing implementation yet.\n");
    exit(1);
}
require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/security-worker.php';
require __DIR__ . '/review-admission.php';

$token = str_repeat('a', 64);
$ownerPassword = 'correct horse battery staple';
$ownerPasswordHash = password_hash($ownerPassword, PASSWORD_DEFAULT);
$completed = 0;
foreach ([
    ['broadsheet', 'articles', 'index.html', '/paper.css', '<main>{{content}}</main>'],
    ['fieldnotes', 'journal', 'feed.xml', '../assets/notes.css', '<aside>Field Notes</aside><section>{{content}}</section>'],
] as [$name, $folder, $listing, $css, $layout]) {
    $tmp = dirname(__DIR__) . '/.test-' . bin2hex(random_bytes(8));
    mkdir($tmp);
    mkdir("$tmp/private");
    fixture($name, "$tmp/site");
    try {
        $sameHost = $name === 'fieldnotes';
        $serviceUrl = $sameHost ? 'https://site.example.test' : 'https://mate.example.test';
        $mount = $sameHost ? '/_staticmate' : '';
        $mcpPath = "$mount/mcp";
        $imageFixture = null;
        $testDownloader = null;
        if (extension_loaded('gd')) {
            $fixtureImage = imagecreatetruecolor(2, 2);
            imagefilledrectangle($fixtureImage, 0, 0, 1, 1, imagecolorallocate($fixtureImage, 10, 90, 180));
            ob_start();
            imagepng($fixtureImage);
            $imageFixture = ob_get_clean();
            $testDownloader = new ImageDownloader(['files.example.test'], 5242880,
                static fn (): array => ['93.184.216.34'],
                static fn () => ['status' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => $imageFixture]);
        }
        $settings = [
            'site_root' => "$tmp/site", 'state_dir' => "$tmp/private",
            'site_url' => 'https://site.example.test', 'service_url' => $serviceUrl, 'service_path_prefix' => $mount,
            'mcp_token' => $token,
            'owner_password_hash' => $ownerPasswordHash,
            'max_replacements' => 12, 'max_publication_bytes' => 4096,
            'image_download_hosts' => ['files.example.test'],
        ];
        $app = new App($settings, imageDownloader: $testDownloader);

        if ($name === 'broadsheet') {
            checkReviewAdmission($app, "$tmp/private", $serviceUrl . $mount . '/review');
            $cleanupClock = 1000;
            mkdir("$tmp/cleanup-private");
            $cleanupStore = new ApprovalStore("$tmp/cleanup-private", static function () use (&$cleanupClock): int {
                return $cleanupClock;
            }, 60);
            $oldApproval = $cleanupStore->createRequest(['type' => 'publication'], []);
            $cleanupStore->transition($oldApproval['id'], 'pending', 'executing');
            $cleanupStore->transition($oldApproval['id'], 'executing', 'published');
            $cleanupClock += 604801;
            $cleanupStore->createRequest(['type' => 'publication'], []);
            check(!is_dir("$tmp/cleanup-private/approvals/{$oldApproval['id']}"),
                'Preparing an approval lazily removes week-old terminal approval bundles');
            $boundedApproval = $cleanupStore->createRequest(['type' => 'publication'], []);
            $firstSession = $cleanupStore->createSession($boundedApproval['id'], '192.0.2.1');
            for ($i = 1; $i < 20; ++$i) {
                check($cleanupStore->createSession($boundedApproval['id'], '192.0.2.1') !== null,
                    'Approval session admitted within peer limit');
            }
            check($cleanupStore->createSession($boundedApproval['id'], '192.0.2.1') === null,
                'Approval session creation is bounded per peer');
            check($cleanupStore->consumeSession($firstSession['handle'], $firstSession['csrf']) !== null
                && $cleanupStore->consumeSession($firstSession['handle'], $firstSession['csrf']) === null,
                'Approval session can be consumed exactly once');
            $replacementSession = $cleanupStore->createSession($boundedApproval['id'], '192.0.2.1');
            check($replacementSession !== null, 'Consuming a session frees capacity');
            for ($i = 1; $i <= 108; ++$i) {
                check($cleanupStore->createSession($boundedApproval['id'], "198.51.100.$i") !== null,
                    'Approval session admitted within global limit');
            }
            check($cleanupStore->createSession($boundedApproval['id'], '203.0.113.1') === null,
                'Approval session creation has a global storage bound');
            check($cleanupStore->reserveLoginAttempt($firstSession['handle'], '192.0.2.1') === null,
                'A consumed approval session cannot reserve a password attempt');
            check($cleanupStore->reserveLoginAttempt($replacementSession['handle'], '192.0.2.1') === 0,
                'An active approval session reserves a password attempt');
            $cleanupClock += 901;
            $freshApproval = $cleanupStore->createRequest(['type' => 'publication'], []);
            check($cleanupStore->createSession($freshApproval['id'], '192.0.2.1') !== null
                && count(glob("$tmp/cleanup-private/approvals/session-*.json")) === 1
                && count(glob("$tmp/cleanup-private/approvals/rate-*.json")) === 0,
                'Expired approval sessions and login rate state are pruned');

            $writer = new ApprovalStore("$tmp/cleanup-private", static fn (): int => $freshApproval['expires_at']);
            $reader = new ApprovalStore("$tmp/cleanup-private", static function () use ($writer, $freshApproval): int {
                $writer->transition($freshApproval['id'], 'pending', 'executing');
                return $freshApproval['expires_at'] + 1;
            });
            check($reader->request($freshApproval['id'])['status'] === 'executing',
                'An expiry read cannot overwrite a concurrent executing transition');
            echo "PASS approval session limits, expiry cleanup and transition race\n";

            $parallelStore = new ApprovalStore("$tmp/cleanup-private");
            $parallelRequest = $parallelStore->createRequest(['type' => 'publication'], []);
            $parallelSession = $parallelStore->createSession($parallelRequest['id'], '192.0.2.2');
            $outcomes = runSecurityWorkers('consume', ["$tmp/cleanup-private", $parallelSession], 4);
            check(count(array_filter($outcomes)) === 1, 'Only one PHP process consumes the browser approval session');
            echo "PASS atomic approval session consumption across processes\n";
        }
        $request = function ($method, $path, $auth = '', $body = '', $headers = []) use ($app, $serviceUrl) {
            return $app->handle(new ServerRequest($method, $serviceUrl . $path, $headers + [
                'Authorization' => $auth, 'Accept' => 'application/json, text/event-stream',
                'Content-Type' => 'application/json',
            ], $body));
        };
        $auth = "Bearer $token";
        check($request('POST', $mcpPath)->getStatusCode() === 401, 'MCP requires credentials');
        $wrongCredential = $request('POST', $mcpPath, 'Bearer ' . str_repeat('b', 64));
        check($wrongCredential->getStatusCode() === 401 && $wrongCredential->getHeaderLine('WWW-Authenticate') === 'Bearer',
            'Credentials are separate and legacy-only challenge remains valid');
        check($request('POST', $mcpPath, $auth, '', ['Origin' => 'https://other.example.test'])->getStatusCode() === 403, 'Reject untrusted origin');
        if ($sameHost) {
            foreach (['/mcp', '/_staticmate-other/mcp', '/_staticmate/config.json', '/_staticmate/../mcp'] as $path) {
                check($request('POST', $path, $auth)->getStatusCode() === 404, "Mount does not serve $path");
            }
        }
        $session = [];
        $rpc = function ($method, $params = null, $notification = false) use ($request, $auth, $mcpPath, &$session) {
            $body = ['jsonrpc' => '2.0', 'method' => $method];
            if (!$notification) {
                $body['id'] = 7;
            }
            if ($params !== null) {
                $body['params'] = $params;
            }
            $response = $request('POST', $mcpPath, $auth, json_encode($body, JSON_THROW_ON_ERROR), $session);
            if ($notification) {
                check($response->getStatusCode() === 202, 'MCP notification was not accepted');
                return [];
            }
            check($response->getStatusCode() === 200, "MCP $method HTTP " . $response->getStatusCode() . ': ' . $response->getBody());
            if ($method === 'initialize') {
                check(!$response->hasHeader('Mcp-Session-Id'), 'StaticMate uses sessionless HTTP');
                $session = ['MCP-Protocol-Version' => '2025-11-25'];
            }
            $decoded = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
            check(($decoded['id'] ?? null) === 7 && isset($decoded['result']), 'MCP reply: ' . json_encode($decoded));
            return $decoded['result'];
        };
        $init = $rpc('initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']]);
        check($init['protocolVersion'] === '2025-11-25', 'MCP version negotiation');
        check($init['serverInfo']['name'] === 'StaticMate' && $init['serverInfo']['version'] === '0.1.1',
            'MCP reports the release version');
        $rpc('notifications/initialized', notification: true);
        $toolListResponse = $request('POST', $mcpPath, $auth,
            '{"jsonrpc":"2.0","id":7,"method":"tools/list","params":{}}', $session);
        $toolListBody = (string) $toolListResponse->getBody();
        $wire = json_decode($toolListBody, flags: JSON_THROW_ON_ERROR);
        check($toolListResponse->getStatusCode() === 200 && ($wire->id ?? null) === 7
            && is_array($wire->result->tools ?? null), 'MCP tool discovery returns the tool list');
        foreach ($wire->result->tools as $definition) {
            check(!property_exists($definition, '_meta') || is_object($definition->_meta),
                "Tool $definition->name metadata must be a JSON object when present");
        }
        $toolDefinitions = array_column(json_decode($toolListBody, true, flags: JSON_THROW_ON_ERROR)['result']['tools'], null, 'name');
        $tools = array_column($toolDefinitions, 'description', 'name');
        check(count($tools) === 11 && isset($tools['edit_article']) && !isset($tools['configure_site'], $tools['publish'], $tools['rollback'])
            && str_contains($tools['request_publication'], 'browser'),
            'Only immutable publication requests cross the MCP approval boundary');
        $fileSchema = $toolDefinitions['upload_image']['inputSchema']['properties']['file'] ?? [];
        check(($toolDefinitions['upload_image']['_meta']['openai/fileParams'] ?? null) === ['file']
            && array_keys($fileSchema['properties'] ?? []) === ['download_url', 'file_id', 'mime_type', 'file_name']
            && ($fileSchema['required'] ?? null) === ['download_url', 'file_id']
            && ($fileSchema['additionalProperties'] ?? true) === false
            && count($toolDefinitions['upload_image']['inputSchema']['oneOf'] ?? []) === 2,
            'Upload tool declares the exact OpenAI file object and fileParams metadata');
        check(!isset($toolDefinitions['create_preview']['inputSchema']['properties']['changes'])
            && !isset($toolDefinitions['update_preview']['inputSchema']['properties']['changes'])
            && isset($toolDefinitions['request_publication']['inputSchema']['properties']['replacements'])
            && ($toolDefinitions['get_request_status']['annotations']['readOnlyHint'] ?? false) === true,
            'Preview tools remain article-only and request status is read-only');
        check(!method_exists(Site::class, 'publish') && !method_exists(Site::class, 'rollback'),
            'Direct Site publication and rollback entry points are removed');
        $modern = $request('POST', $mcpPath, $auth, json_encode([
            'jsonrpc' => '2.0', 'id' => 8, 'method' => 'server/discover',
            'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => (object) []]],
        ], JSON_THROW_ON_ERROR), ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'server/discover']);
        check($modern->getStatusCode() === 200
            && (json_decode((string) $modern->getBody(), true, flags: JSON_THROW_ON_ERROR)['result']['supportedVersions'] ?? []) === ['2026-07-28'],
            'Modern MCP discovery failed: ' . $modern->getStatusCode() . ' ' . $modern->getBody());
        $tool = function ($name, $arguments = []) use ($rpc) {
            $result = $rpc('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
            check(!($result['isError'] ?? false), "Tool $name failed: " . json_encode($result));
            return $result['structuredContent'] ?? json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
        };
        $publishTool = function (array $arguments) use ($tool, $app): array {
            $pending = $tool('request_publication', $arguments + ['imageIds' => []]);
            check($pending['status'] === 'pending' && $pending['published'] === false,
                'Publication request remains private and pending');
            return $app->site->executeRequest($pending['requestId']);
        };
        $rollbackTool = function (string $publicationId) use ($tool, $app): array {
            $pending = $tool('request_rollback', ['publicationId' => $publicationId]);
            check($pending['status'] === 'pending' && $pending['published'] === false,
                'Rollback request remains pending');
            return $app->site->executeRequest($pending['requestId']);
        };
        check(in_array($folder, array_column($tool('inspect_site')['entries'], 'name'), true), 'Fixture folder discoverable');
        if ($name === 'fieldnotes') {
            check(in_array('site.min.js', array_column($tool('inspect_site', ['directory' => 'assets'])['entries'], 'name'), true)
                && str_contains($tool('read_file', ['path' => 'assets/site.min.js'])['content'], 'dataset.notes'),
                'Discovery reads ordinary multi-extension static files');

            mkdir("$tmp/site/large");
            $expected = [];
            for ($i = 1006; $i >= 0; --$i) {
                $entry = sprintf('entry-%04d', $i);
                if ($i % 2 === 0) {
                    mkdir("$tmp/site/large/$entry");
                    $expected[] = ['name' => $entry, 'type' => 'directory'];
                } else {
                    file_put_contents("$tmp/site/large/$entry.html", '<title>Page</title>');
                    $expected[] = ['name' => "$entry.html", 'type' => 'file'];
                }
            }
            $expected = array_reverse($expected);
            file_put_contents("$tmp/site/large/.hidden.html", '<title>Hidden</title>');
            file_put_contents("$tmp/site/large/unsupported.php", 'Unsupported type');
            if (@symlink("$tmp/private", "$tmp/site/large/linked")) {
                rejected(fn () => $app->site->inspectSite('large/linked', 1, 50), 'Symbolic links');
            } elseif (PHP_OS_FAMILY !== 'Windows') {
                throw new \RuntimeException('Could not create paginated inspection symlink fixture');
            }
            rejected(fn () => $app->site->inspectSite('../private', 1, 50), 'path');

            $page = $tool('inspect_site', ['directory' => 'large']);
            check(count($page['entries']) === 200 && $page['truncated'], 'Legacy inspection defaults to a capped first page');
            check(($page['nextOffset'] ?? null) === 200, 'Large inspection supplies a continuation');
            check($page['entries'] === array_slice($expected, 0, 200), 'First page sorts the entire eligible directory before slicing');

            $offset = 0;
            $collected = [];
            do {
                $page = $tool('inspect_site', ['directory' => 'large', 'offset' => $offset, 'limit' => 83]);
                check($page['directory'] === 'large' && $page['entries'] === array_slice($expected, $offset, 83),
                    "Page at offset $offset is alphabetical and keeps the existing entry shape");
                array_push($collected, ...$page['entries']);
                $next = count($collected) < count($expected) ? count($collected) : null;
                check(array_key_exists('nextOffset', $page) && $page['nextOffset'] === $next
                    && $page['truncated'] === ($next !== null), 'Pagination points to the next eligible entry or stops');
                $offset = $page['nextOffset'];
            } while ($offset !== null);
            check($collected === $expected, 'All 1,007 eligible files and directories are discoverable exactly once');
            $page = $tool('inspect_site', ['directory' => 'large', 'offset' => count($expected)]);
            check($page['entries'] === [] && !$page['truncated'] && $page['nextOffset'] === null, 'End offset returns an empty final page');
            foreach ([[-1, 83], [0, 0], [0, 201]] as [$offset, $limit]) {
                rejected(fn () => $app->site->inspectSite('large', $offset, $limit), 'offset');
            }
            echo "PASS paginated inspection of 1,007 entries\n";
        }
        $before = $tool('read_file', ['path' => $listing]);
        check($before['sha256'] === hash_file('sha256', "$tmp/site/$listing"), 'Inspection returns exact base hash');
        file_put_contents("$tmp/private/secret.json", '{"private":true}');
        file_put_contents("$tmp/site/.hidden.json", '{"private":true}');
        foreach (['../private/secret.json', '.hidden.json', 'unknown.php', 'C:/secret.json'] as $path) {
            rejected(fn () => $app->site->readFile($path), 'path');
        }
        if (@symlink("$tmp/private", "$tmp/site/linked")) {
            rejected(fn () => $app->site->readFile('linked/secret.json'), 'path');
        } elseif (PHP_OS_FAMILY !== 'Windows') {
            throw new \RuntimeException('Could not create symlink fixture');
        } else {
            echo "SKIP Windows symlink test ($name): symlink creation unavailable\n";
        }
        $completed += 3;

        $template = '<!doctype html><!-- Old <head> marker --><html><head><title>{{title}}</title><link rel="stylesheet" href="' . $css . '"></head><body>' . $layout . '</body></html>';
        $app->site->configureSite($template, $folder, [$listing], $folder);
        check(is_file("$tmp/private/site.json"), 'Configuration is private and persistent');
        if ($name === 'broadsheet') {
            $cliConfig = "$tmp/config.json";
            file_put_contents($cliConfig, json_encode([
                'site_root' => "$tmp/site", 'state_dir' => "$tmp/private",
                'site_url' => 'https://site.example.test', 'service_url' => $serviceUrl,
                'service_path_prefix' => $mount, 'mcp_token' => $token,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $runConfigure = static function (array $arguments) use ($cliConfig): array {
                $process = proc_open(array_merge([PHP_BINARY, dirname(__DIR__) . '/bin/configure-site.php'], $arguments),
                    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, ['STATICMATE_CONFIG' => $cliConfig]);
                check(is_resource($process), 'Local configuration CLI starts');
                fclose($pipes[0]);
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                return [proc_close($process), $stdout, $stderr];
            };
            // Existing installations have drafts created before the images field was introduced.
            $preImageDraft = $app->site->createPreview("$folder/pre-image-draft.html", 'Old draft', 'Legacy format');
            $preImagePath = "$tmp/private/draft-{$preImageDraft['id']}.json";
            $preImageState = json_decode(file_get_contents($preImagePath), true, flags: JSON_THROW_ON_ERROR);
            unset($preImageState['images']);
            file_put_contents($preImagePath, json_encode($preImageState, JSON_THROW_ON_ERROR));
            $beforeConfig = file_get_contents("$tmp/private/site.json");
            [$showExit, $showOut] = $runConfigure(['--show']);
            check($showExit === 0 && str_contains($showOut, '"articleDirectory": "articles"')
                && str_contains($showOut, '"hasTemplate": true') && !str_contains($showOut, '<!doctype'),
                'Local configuration show is secret-free and read-only');
            [$dryExit, $dryOut] = $runConfigure(['--images-directory', $folder]);
            check($dryExit === 0 && str_contains($dryOut, 'Dry run')
                && file_get_contents("$tmp/private/site.json") === $beforeConfig,
                'Local configuration changes default to a dry run');
            [$applyExit] = $runConfigure(['--images-directory', $folder, '--apply']);
            $appliedConfig = json_decode(file_get_contents("$tmp/private/site.json"), true, flags: JSON_THROW_ON_ERROR);
            check($applyExit === 0 && $appliedConfig['imagesDirectory'] === $folder
                && $appliedConfig['articleDirectory'] === $folder && $appliedConfig['editableFiles'] === [$listing]
                && $appliedConfig['template'] === $template,
                'Local configuration apply preserves unspecified existing settings');
            check(is_file($preImagePath),
                'Local configuration accepts and preserves active pre-image-format drafts');
            $preImageState['expires'] = time() - 1;
            file_put_contents($preImagePath, json_encode($preImageState, JSON_THROW_ON_ERROR));
            $app->site->createPreview("$folder/legacy-cleanup-probe.html", 'Cleanup', 'Legacy expiry');
            check(!is_file($preImagePath),
                'Lazy cleanup removes expired pre-image-format drafts without crashing');
            [$conflictExit] = $runConfigure(['--images-directory', $folder, '--clear-images-directory']);
            check($conflictExit !== 0, 'Contradictory local configuration flags fail closed');
        }
        $expired = $tool('create_preview', ['articlePath' => "$folder/expired.html", 'title' => 'Expired', 'markdown' => 'Old']);
        $expiredState = "$tmp/private/draft-{$expired['id']}.json";
        $expiredDraft = json_decode(file_get_contents($expiredState), true, flags: JSON_THROW_ON_ERROR);
        $expiredDraft['expires'] = time() - 1;
        file_put_contents($expiredState, json_encode($expiredDraft, JSON_THROW_ON_ERROR));
        $expiredResponse = $request('GET', parse_url($expired['previewUrl'], PHP_URL_PATH));
        check($expiredResponse->getStatusCode() === 404
            && str_contains($expiredResponse->getHeaderLine('X-Robots-Tag'), 'noindex')
            && str_contains($expiredResponse->getHeaderLine('Cache-Control'), 'no-store'),
            'Expired preview capability is unavailable and remains uncached and unindexed');
        $article = "$folder/next.html";
        $replacement = $name === 'broadsheet' ? '<!doctype html><title>Updated front page</title>'
            : '<rss version="2.0"><channel><title>Updated notes</title></channel></rss>';
        $changes = [['path' => $listing, 'content' => $replacement, 'expectedSha256' => $before['sha256']]];
        $legacy = $app->site->createPreview("$folder/legacy.html", 'Legacy', 'Old workflow');
        $legacyStatePath = "$tmp/private/draft-{$legacy['id']}.json";
        $legacyState = json_decode(file_get_contents($legacyStatePath), true, flags: JSON_THROW_ON_ERROR);
        $legacyState['files'][] = ['path' => $listing, 'before' => $before['content'], 'after' => $replacement, 'mode' => 0644];
        file_put_contents($legacyStatePath, json_encode($legacyState, JSON_THROW_ON_ERROR));
        $legacyRevision = hash('sha256', json_encode($legacyState, JSON_THROW_ON_ERROR));
        rejected(fn () => publishApproved($app->site, $legacy['id'], $legacyRevision), 'article-only workflow');
        $draft = $tool('create_preview', ['articlePath' => $article, 'title' => 'A & B', 'markdown' => '**First**']);
        $previewPath = parse_url($draft['previewUrl'], PHP_URL_PATH);
        check(preg_match('/^[a-f0-9]{32}$/D', $draft['id']) === 1, 'Preview IDs retain 128 bits of randomness');
        check($draft['previewUrl'] === "$serviceUrl$mount/preview/" . $draft['id'], 'Preview URL uses the configured mount');
        $preview = $request('GET', $previewPath);
        check($preview->getStatusCode() === 200 && str_contains($preview->getHeaderLine('X-Robots-Tag'), 'noindex')
            && str_contains($preview->getHeaderLine('Cache-Control'), 'no-store')
            && str_contains($preview->getHeaderLine('Content-Security-Policy'), 'sandbox')
            && str_contains($preview->getHeaderLine('Content-Security-Policy'), $serviceUrl)
            && !$preview->hasHeader('WWW-Authenticate'), 'Random preview URL is uncredentialed, uncached, unindexed and sandboxed');
        $review = $request('GET', "$previewPath/changes");
        $proposal = json_decode((string) $review->getBody(), true, flags: JSON_THROW_ON_ERROR);
        check($review->getStatusCode() === 200 && $proposal['revision'] === $draft['revision']
            && count($proposal['files']) === 1 && $proposal['files'][0]['path'] === $article,
            'Review shows only the exact staged article and revision');
        $html = (string) $preview->getBody();
        check(str_contains($html, '<strong>First</strong>') && str_contains($html, $css)
            && str_contains($html, 'A &amp; B') && str_contains($html, "<html><head><base href=\"https://site.example.test/$article\""),
            'Preview inserts its base in the real head and resolves site asset paths');
        check(!file_exists("$tmp/site/$article"), 'Preview is not public');
        $new = $tool('update_preview', ['id' => $draft['id'], 'title' => 'Second', 'markdown' => '**Revised** <script>bad()</script>']);
        check($new['previewUrl'] === $draft['previewUrl'] && $new['revision'] !== $draft['revision'], 'Stable URL, new revision');
        check(str_contains((string) $request('GET', $previewPath)->getBody(), '<strong>Revised</strong>'), 'Stable URL serves new revision');
        if (extension_loaded('gd')) {
            $imageBytes = $imageFixture;
            $uploaded = $tool('upload_image', ['id' => $new['id'], 'file' => [
                'download_url' => 'https://files.example.test/generated.png', 'file_id' => 'opaque-chatgpt-file-id',
                'mime_type' => 'application/octet-stream', 'file_name' => 'untrusted-name.svg',
            ]]);
            check(preg_match('/^[a-f0-9]{32}$/D', $uploaded['imageId']) === 1
                && $uploaded['revision'] !== $new['revision'] && !file_exists("$tmp/site/{$uploaded['path']}"),
                'ChatGPT file input stages a decoded server-named private image and rotates the draft revision');
            $foreign = $tool('create_preview', ['articlePath' => "$folder/foreign-image.html", 'title' => 'Foreign', 'markdown' => 'No image']);
            rejected(fn () => $app->site->imageAsset($foreign['id'], $uploaded['imageId']), 'not found');
            $images = $tool('list_images', ['id' => $new['id']]);
            check(count($images['images']) === 1 && $images['images'][0]['sha256'] === hash('sha256', (string) $request('GET', parse_url($uploaded['previewUrl'], PHP_URL_PATH))->getBody()),
                'Staged image listing and narrow preview asset return the verified normalized image');
            $asset = $request('GET', parse_url($uploaded['previewUrl'], PHP_URL_PATH));
            check($asset->getStatusCode() === 200 && $asset->getHeaderLine('Content-Type') === 'image/png'
                && str_contains($asset->getHeaderLine('Cache-Control'), 'no-store')
                && $asset->getHeaderLine('X-Content-Type-Options') === 'nosniff',
                'Draft asset route is typed, private, uncached and nosniff');
            $withImage = $tool('update_preview', ['id' => $new['id'], 'html' => '<!doctype html><html><head><title>Image</title>'
                . '<meta property="og:image" content="' . $uploaded['url'] . '"></head><body><img src="/' . $uploaded['path'] . '"></body></html>']);
            $mapped = (string) $request('GET', $previewPath)->getBody();
            check(substr_count($mapped, $uploaded['previewUrl']) === 2 && $withImage['revision'] !== $uploaded['revision'],
                'Preview copy maps final absolute and root-relative image references without changing authored bytes');
            $normalizedFixture = (new ImageProcessor())->normalize($imageBytes);
            $extraImageIds = [];
            for ($index = 0; $index < 15; $index++) {
                $extraImageIds[] = $app->site->stageImage($new['id'], $normalizedFixture)['imageId'];
            }
            rejected(fn () => $app->site->stageImage($new['id'], $normalizedFixture), 'at most 16');
            foreach ($extraImageIds as $extraImageId) {
                $app->site->removeImage($new['id'], $extraImageId);
            }
            ob_start();
            imagejpeg($fixtureImage);
            $differentFormat = (new ImageProcessor())->normalize(ob_get_clean());
            rejected(fn () => $app->site->stageImage($new['id'], $differentFormat,
                replaceImageId: $uploaded['imageId']), 'format');
            $replaced = $tool('upload_image', ['id' => $new['id'], 'base64' => base64_encode($imageBytes),
                'replaceImageId' => $uploaded['imageId']]);
            check($replaced['imageId'] === $uploaded['imageId'] && $replaced['revision'] !== $withImage['revision'],
                'Replacing a staged image keeps its opaque identity and invalidates approval revisions');
            $removed = $tool('remove_image', ['id' => $new['id'], 'imageId' => $uploaded['imageId']]);
            check($removed['images'] === [] && $removed['revision'] !== $replaced['revision'],
                'Removing a staged image rotates the draft revision');
            rejected(fn () => $app->site->stageImage(str_repeat('f', 32), ['bytes' => $imageBytes]), 'Preview');
            $new = $tool('update_preview', ['id' => $new['id'], 'title' => 'Second', 'markdown' => '**Revised** <script>bad()</script>']);
        }
        $stale = $rpc('tools/call', ['name' => 'request_publication', 'arguments' => [
            'id' => $draft['id'], 'revision' => $draft['revision'], 'imageIds' => [], 'replacements' => $changes,
        ]]);
        check(($stale['isError'] ?? false) && str_contains($stale['structuredContent']['error'], 'revision'), 'MCP returns actionable stale-revision error');
        file_put_contents("$tmp/site/$listing", 'External change');
        rejected(fn () => publishApproved($app->site, $new['id'], $new['revision'], $changes), 'changed');
        file_put_contents("$tmp/site/$listing", $before['content']);
        rejected(fn () => $app->site->createPreview("$folder/deny.php", 'No', 'No'), 'path');
        rejected(fn () => $app->site->createPreview("$folder/deny.php.html", 'No', 'No'), 'path');
        rejected(fn () => $app->site->createPreview("$folder/" . ($name === 'broadsheet' ? 'welcome.html' : 'first.html'), 'No', 'No'), 'exists');
        $completed += 4;

        $GLOBALS['failRename'] = $listing;
        $GLOBALS['articleBeforeFailure'] = "$tmp/site/$article";
        rejected(fn () => publishApproved($app->site, $new['id'], $new['revision'], $changes), 'restored');
        check($GLOBALS['failRename'] === null && $GLOBALS['sawAppliedArticle'], 'Fault occurred after the first file was installed');
        check(!file_exists("$tmp/site/$article") && file_get_contents("$tmp/site/$listing") === $before['content'], 'Failed transaction restored original state');
        $pending = $tool('request_publication', ['id' => $new['id'], 'revision' => $new['revision'],
            'imageIds' => [], 'replacements' => $changes]);
        check(!file_exists("$tmp/site/$article") && $tool('get_request_status', ['requestId' => $pending['requestId']])['status'] === 'pending',
            'Preparing an immutable request does not publish');
        $staged = $app->site->preview($new['id']);
        $orphan = "$tmp/private/write-" . str_repeat('d', 32);
        file_put_contents($orphan, $staged['files'][0]['after']);
        check(link($orphan, "$tmp/site/$article"), 'Simulate an interrupted process after installing the first file');
        file_put_contents("$tmp/private/pending.json", json_encode(['id' => $new['id'], 'status' => 'published', 'files' => $staged['files']], JSON_THROW_ON_ERROR));
        rejected(fn () => $app->site->requestPublication($new['id'], $draft['revision']), 'needs recovery');
        clearstatcache(true);
        check(file_exists("$tmp/site/$article") && file_exists($orphan) && file_exists("$tmp/private/pending.json"),
            'Preparing a request never performs public recovery writes');
        $reviewPath = parse_url($pending['reviewUrl'], PHP_URL_PATH);
        $reviewResponse = $request('GET', $reviewPath);
        if ($name === 'broadsheet') {
            $limitedPeer = new ServerRequest('GET', $serviceUrl . $reviewPath, serverParams: ['REMOTE_ADDR' => '192.0.2.10']);
            for ($i = 0; $i < 20; ++$i) {
                check($app->handle($limitedPeer)->getStatusCode() === 200, 'Review page is available within the per-peer cap');
            }
            $limitedReview = $app->handle($limitedPeer);
            check($limitedReview->getStatusCode() === 429 && $limitedReview->getHeaderLine('Retry-After') === '900'
                && !$limitedReview->hasHeader('Set-Cookie'), 'At capacity, HTTP review returns a retry period and no session');
        }
        preg_match('/name="csrf" value="([^"]+)"/', (string) $reviewResponse->getBody(), $csrfMatch);
        preg_match('/StaticMateApproval=([^;]+)/', $reviewResponse->getHeaderLine('Set-Cookie'), $cookieMatch);
        check($reviewResponse->getStatusCode() === 200 && isset($csrfMatch[1], $cookieMatch[1])
            && str_contains((string) $reviewResponse->getBody(), htmlspecialchars($article, ENT_QUOTES, 'UTF-8'))
            && str_contains((string) $reviewResponse->getBody(), '&lt;!doctype html&gt;')
            && str_contains((string) $reviewResponse->getBody(), 'Open sandboxed article preview')
            && str_contains((string) $reviewResponse->getBody(), 'Open complete proposed source')
            && str_contains((string) $reviewResponse->getBody(), 'Proposed size:')
            && str_contains($reviewResponse->getHeaderLine('Content-Security-Policy'), "default-src 'none'")
            && str_contains($reviewResponse->getHeaderLine('X-Robots-Tag'), 'noindex')
            && $reviewResponse->getHeaderLine('Referrer-Policy') === 'same-origin'
            && str_contains($reviewResponse->getHeaderLine('Set-Cookie'), 'Secure')
            && str_contains($reviewResponse->getHeaderLine('Set-Cookie'), 'HttpOnly')
            && str_contains($reviewResponse->getHeaderLine('Set-Cookie'), 'SameSite=Lax'),
            'Review page escapes the frozen manifest and creates a secure CSRF session');
        check((string) $request('GET', "$reviewPath/text/0/after")->getBody() === $staged['files'][0]['after'],
            'Review offers the complete frozen text bytes separately from its bounded inline display');
        $formHeaders = ['Content-Type' => 'application/x-www-form-urlencoded', 'Origin' => $serviceUrl,
            'Cookie' => 'StaticMateApproval=' . $cookieMatch[1]];
        $form = ['csrf' => $csrfMatch[1], 'password' => $ownerPassword];
        check($request('POST', $reviewPath, $auth, http_build_query($form), array_replace($formHeaders, ['Origin' => 'https://other.example.test']))->getStatusCode() === 403
            && is_file("$tmp/private/pending.json") && file_get_contents("$tmp/site/$listing") === $before['content'],
            'Bearer credentials and a wrong browser origin cannot approve');
        check($request('POST', $reviewPath, '', http_build_query(array_replace($form, ['csrf' => 'wrong'])), $formHeaders)->getStatusCode() === 400
            && is_file("$tmp/private/pending.json") && file_get_contents("$tmp/site/$listing") === $before['content'],
            'Approval requires the session-bound CSRF token');
        check($request('POST', $reviewPath, '', http_build_query(array_replace($form, ['password' => 'wrong'])), $formHeaders)->getStatusCode() === 401
            && is_file("$tmp/private/pending.json") && file_get_contents("$tmp/site/$listing") === $before['content'],
            'Approval requires the owner password');
        if (PHP_OS_FAMILY === 'Windows') {
            // Windows uses the fixture shims above for the Linux publication filesystem calls.
            $approval = $request('POST', $reviewPath, '', http_build_query($form), $formHeaders);
            check($approval->getStatusCode() === 200 && str_contains((string) $approval->getBody(), 'Published'),
                'Owner browser POST executes the frozen publication');
        } else {
            $outcomes = runSecurityWorkers('approve', [$settings, $serviceUrl . $reviewPath, $formHeaders, $form], 2);
            sort($outcomes);
            check($outcomes === [200, 409] || $outcomes === [200, 400],
                'Only one concurrent owner POST executes the frozen publication');
            echo "PASS concurrent browser approval across processes ($name)\n";
        }
        $published = ['publicationId' => $new['id'], 'paths' => [$article, $listing]];
        check($request('POST', $reviewPath, '', http_build_query($form), $formHeaders)->getStatusCode() === 409,
            'Consumed browser approval cannot be replayed');
        check(str_contains((string) $request('GET', $reviewPath)->getBody(), '<h1>Published</h1>'),
            'Completed review URLs render a plain terminal result page');
        check(!file_exists($orphan) && !file_exists("$tmp/private/pending.json"),
            'Approved execution recovers an interrupted publication before applying frozen bytes');
        check($tool('get_request_status', ['requestId' => $pending['requestId']])['status'] === 'published',
            'Read-only request status reports publication accurately');
        check(count($published['paths']) === 2 && file_get_contents("$tmp/site/$listing") === $replacement, 'All approved files published');
        $html = file_get_contents("$tmp/site/$article");
        check(str_contains($html, '<strong>Revised</strong>') && !str_contains($html, '<script>'), 'Published article uses reviewed content');
        check($request('GET', $previewPath)->getStatusCode() === 404, 'Completed preview is retired');
        $publicationStatePath = "$tmp/private/publication-{$published['publicationId']}.json";
        $compatibleRecord = json_decode(file_get_contents($publicationStatePath), true, flags: JSON_THROW_ON_ERROR);
        foreach ($compatibleRecord['files'] as &$compatibleFile) {
            unset($compatibleFile['kind']);
        }
        unset($compatibleFile);
        file_put_contents($publicationStatePath, json_encode($compatibleRecord, JSON_THROW_ON_ERROR));
        file_put_contents("$tmp/site/$listing", 'External change');
        rejected(fn () => rollbackApproved($app->site, $published['publicationId']), 'changed');
        file_put_contents("$tmp/site/$listing", $replacement);
        $rollbackTool($published['publicationId']);
        check(!file_exists("$tmp/site/$article") && file_get_contents("$tmp/site/$listing") === $before['content'], 'Rollback restored listing and removed new article');
        if (extension_loaded('gd')) {
            $imageDraft = $app->site->createPreview("$folder/image-package.html",
                html: '<!doctype html><html><head><title>Image package</title></head><body></body></html>');
            $normalized = (new ImageProcessor())->normalize($imageFixture);
            $selectedImage = $app->site->stageImage($imageDraft['id'], $normalized);
            $unselectedImage = $app->site->stageImage($imageDraft['id'], $normalized);
            $imageDraft = $app->site->updatePreview($imageDraft['id'], html: '<!doctype html><html><head><title>Image package</title></head>'
                . '<body><img src="/' . $selectedImage['path'] . '"></body></html>');
            if (PHP_OS_FAMILY !== 'Windows') {
                $caseCollision = dirname("$tmp/site/{$selectedImage['path']}") . '/' . strtoupper(basename($selectedImage['path']));
                file_put_contents($caseCollision, 'collision');
                rejected(fn () => $app->site->requestPublication($imageDraft['id'], $imageDraft['revision'], [$selectedImage['imageId']]), 'collision');
                unlink($caseCollision);
            }
            $staleImageRequest = $app->site->requestPublication($imageDraft['id'], $imageDraft['revision'], [$selectedImage['imageId']]);
            $selectedImage = $app->site->stageImage($imageDraft['id'], $normalized, replaceImageId: $selectedImage['imageId']);
            rejected(fn () => $app->site->executeRequest($staleImageRequest['requestId']), 'stale');
            $failedImageRequest = $app->site->requestPublication($imageDraft['id'], $selectedImage['revision'], [$selectedImage['imageId']]);
            $GLOBALS['failLink'] = 'image-package.html';
            $GLOBALS['imageBeforeFailure'] = "$tmp/site/{$selectedImage['path']}";
            rejected(fn () => $app->site->executeRequest($failedImageRequest['requestId']), 'restored');
            check($GLOBALS['sawImageBeforeFailure'] && !file_exists($GLOBALS['imageBeforeFailure'])
                && !file_exists("$tmp/site/$folder/image-package.html"),
                'Interrupted package recovery reverses an installed image after proving image-before-HTML order');
            $occupiedImageRequest = $app->site->requestPublication($imageDraft['id'], $selectedImage['revision'], [$selectedImage['imageId']]);
            file_put_contents("$tmp/site/{$selectedImage['path']}", 'external destination');
            rejected(fn () => $app->site->executeRequest($occupiedImageRequest['requestId']), 'stale');
            check($app->site->requestStatus($occupiedImageRequest['requestId'])['status'] === 'stale',
                'A public image destination changed after review marks the frozen request stale');
            unlink("$tmp/site/{$selectedImage['path']}");
            $imageRequest = $app->site->requestPublication($imageDraft['id'], $selectedImage['revision'], [$selectedImage['imageId']]);
            $imageReviewPath = $mount . '/review/' . $imageRequest['requestId'];
            $imageReview = $request('GET', $imageReviewPath);
            $imageAssetPath = "$imageReviewPath/asset/{$selectedImage['imageId']}";
            check(str_contains((string) $imageReview->getBody(), '<img')
                && (string) $request('GET', $imageAssetPath)->getBody() === $normalized['bytes'],
                'Owner review shows the exact selected frozen image through a narrow request asset route');
            $imagePublished = $app->site->executeRequest($imageRequest['requestId']);
            $binaryRecord = json_decode(file_get_contents("$tmp/private/publication-{$imagePublished['publicationId']}.json"),
                true, flags: JSON_THROW_ON_ERROR);
            check($imagePublished['paths'][0] === $selectedImage['path']
                && file_get_contents("$tmp/site/{$selectedImage['path']}") === $normalized['bytes']
                && !file_exists("$tmp/site/{$unselectedImage['path']}")
                && (glob("$tmp/private/image-{$imageDraft['id']}-*.bin") ?: []) === []
                && $binaryRecord['files'][0]['kind'] === 'image'
                && str_starts_with($binaryRecord['files'][0]['afterBlob'], 'binary-')
                && is_file("$tmp/private/{$binaryRecord['files'][0]['afterBlob']}")
                && !array_key_exists('after', $binaryRecord['files'][0]),
                'Publishing retires staged image blobs while retaining the binary rollback snapshot');
            file_put_contents("$tmp/site/{$selectedImage['path']}", 'external');
            rejected(fn () => rollbackApproved($app->site, $imagePublished['publicationId']), 'changed');
            file_put_contents("$tmp/site/{$selectedImage['path']}", $normalized['bytes']);
            $imageRollbackRequest = $app->site->requestRollback($imagePublished['publicationId']);
            $imageRollbackPath = "$mount/review/{$imageRollbackRequest['requestId']}";
            check(str_contains((string) $request('GET', $imageRollbackPath)->getBody(), 'deleted: ' . $selectedImage['path'])
                && (string) $request('GET', "$imageRollbackPath/asset/{$selectedImage['imageId']}")->getBody() === $normalized['bytes'],
                'Rollback review independently shows the exact image removal and its frozen bytes');
            $imageRollback = $app->site->executeRequest($imageRollbackRequest['requestId']);
            check(!file_exists("$tmp/site/{$selectedImage['path']}")
                && !file_exists("$tmp/site/$folder/image-package.html")
                && $imageRollback['paths'][count($imageRollback['paths']) - 1] === $selectedImage['path'],
                'Approved rollback reverses the package and removes only the unchanged published image');
            if ($name === 'broadsheet') {
                $boundedSite = new Site(['site_root' => "$tmp/site", 'state_dir' => "$tmp/private", 'max_approval_bytes' => 64]);
                $boundedDraft = $boundedSite->createPreview("$folder/bounded-package.html",
                    html: '<!doctype html><html><head><title>Bounded</title></head><body></body></html>');
                $boundedImage = $boundedSite->stageImage($boundedDraft['id'], $normalized);
                rejected(fn () => $boundedSite->requestPublication($boundedDraft['id'], $boundedImage['revision'], [$boundedImage['imageId']]), '64');
            }

            $expiredImageDraft = $app->site->createPreview("$folder/expired-image.html",
                html: '<!doctype html><html><head><title>Expired image</title></head><body></body></html>');
            $expiredImage = $app->site->stageImage($expiredImageDraft['id'], $normalized);
            $expiredDraftPath = "$tmp/private/draft-{$expiredImageDraft['id']}.json";
            $expiredDraftState = json_decode(file_get_contents($expiredDraftPath), true, flags: JSON_THROW_ON_ERROR);
            $expiredDraftState['expires'] = time() - 1;
            file_put_contents($expiredDraftPath, json_encode($expiredDraftState, JSON_THROW_ON_ERROR));
            $app->site->createPreview("$folder/housekeeping-probe.html",
                html: '<!doctype html><html><head><title>Housekeeping</title></head><body></body></html>');
            check(!file_exists($expiredDraftPath)
                && (glob("$tmp/private/image-{$expiredImageDraft['id']}-*.bin") ?: []) === [],
                'A state-changing operation removes expired drafts and their staged image blobs');
        }
        if ($name === 'broadsheet') {
            $disabledDraft = $app->site->createPreview("$folder/approval-disabled.html", html: '<!doctype html><html><head><title>Disabled</title></head><body></body></html>');
            $disabledRequest = $app->site->requestPublication($disabledDraft['id'], $disabledDraft['revision']);
            $disabledApp = new App([
                'site_root' => "$tmp/site", 'state_dir' => "$tmp/private",
                'site_url' => 'https://site.example.test', 'service_url' => $serviceUrl, 'service_path_prefix' => $mount,
                'mcp_token' => $token,
            ]);
            $disabledResponse = $disabledApp->handle(new ServerRequest('GET', $serviceUrl . $mount . '/review/' . $disabledRequest['requestId']));
            check($disabledResponse->getStatusCode() === 200
                && str_contains((string) $disabledResponse->getBody(), 'Owner approval password is not configured')
                && !str_contains((string) $disabledResponse->getBody(), '<button'),
                'Static-token-only installation fails closed until an owner password hash is configured');
            $rateDraft = $app->site->createPreview("$folder/rate-limited.html", html: '<!doctype html><html><head><title>Rate</title></head><body></body></html>');
            $rateRequest = $app->site->requestPublication($rateDraft['id'], $rateDraft['revision']);
            $ratePath = $mount . '/review/' . $rateRequest['requestId'];
            $ratePage = $request('GET', $ratePath);
            preg_match('/name="csrf" value="([^"]+)"/', (string) $ratePage->getBody(), $rateCsrf);
            preg_match('/StaticMateApproval=([^;]+)/', $ratePage->getHeaderLine('Set-Cookie'), $rateCookie);
            $rateHeaders = ['Content-Type' => 'application/x-www-form-urlencoded', 'Origin' => $serviceUrl,
                'Cookie' => 'StaticMateApproval=' . $rateCookie[1]];
            for ($attempt = 0; $attempt < 5; ++$attempt) {
                $request('POST', $ratePath, '', http_build_query(['csrf' => $rateCsrf[1], 'password' => 'wrong']), $rateHeaders);
            }
            $limited = $request('POST', $ratePath, '', http_build_query(['csrf' => $rateCsrf[1], 'password' => $ownerPassword]), $rateHeaders);
            check($limited->getStatusCode() === 429 && (int) $limited->getHeaderLine('Retry-After') > 0
                && !file_exists("$tmp/site/$folder/rate-limited.html"),
                'Repeated owner password failures are rate limited without publishing');

            $uncommittedDraft = $app->site->createPreview("$folder/uncommitted-approval.html", html: '<!doctype html><html><head><title>Crash</title></head><body></body></html>');
            $uncommittedRequest = $app->site->requestPublication($uncommittedDraft['id'], $uncommittedDraft['revision']);
            $uncommittedStatePath = "$tmp/private/approvals/{$uncommittedRequest['requestId']}/request.json";
            $uncommittedState = json_decode(file_get_contents($uncommittedStatePath), true, flags: JSON_THROW_ON_ERROR);
            $uncommittedState['status'] = 'executing';
            file_put_contents($uncommittedStatePath, json_encode($uncommittedState, JSON_THROW_ON_ERROR));
            rejected(fn () => $app->site->executeRequest($uncommittedRequest['requestId']), 'failed');
            check($app->site->requestStatus($uncommittedRequest['requestId'])['status'] === 'failed'
                && !file_exists("$tmp/site/$folder/uncommitted-approval.html"),
                'Crash after request consumption but before a journal finalizes failed without publishing');

            $committedDraft = $app->site->createPreview("$folder/committed-approval.html", html: '<!doctype html><html><head><title>Committed</title></head><body></body></html>');
            $committedRequest = $app->site->requestPublication($committedDraft['id'], $committedDraft['revision']);
            $committedResult = $app->site->executeRequest($committedRequest['requestId']);
            $committedStatePath = "$tmp/private/approvals/{$committedRequest['requestId']}/request.json";
            $committedState = json_decode(file_get_contents($committedStatePath), true, flags: JSON_THROW_ON_ERROR);
            $committedState['status'] = 'executing';
            unset($committedState['finished_at'], $committedState['publicationId']);
            file_put_contents($committedStatePath, json_encode($committedState, JSON_THROW_ON_ERROR));
            $reconciled = $app->site->executeRequest($committedRequest['requestId']);
            check($reconciled['publicationId'] === $committedResult['publicationId']
                && $app->site->requestStatus($committedRequest['requestId'])['status'] === 'published',
                'Crash after the publication record reconciles to published without a second write');
            rollbackApproved($app->site, $committedResult['publicationId']);

            $postCommitDraft = $app->site->createPreview("$folder/post-commit-approval.html",
                html: '<!doctype html><html><head><title>Post commit</title></head><body></body></html>');
            $postCommitRequest = $app->site->requestPublication($postCommitDraft['id'], $postCommitDraft['revision']);
            $GLOBALS['failApprovalStateAfterCommit'] = "$tmp/private/approvals/{$postCommitRequest['requestId']}/request.json";
            $GLOBALS['committedPublicationState'] = "$tmp/private/publication-{$postCommitDraft['id']}.json";
            rejected(fn () => $app->site->executeRequest($postCommitRequest['requestId']), 'persist');
            check(file_exists("$tmp/site/$folder/post-commit-approval.html"),
                'A failed post-commit approval write does not undo committed public files');
            $postCommitState = json_decode(file_get_contents(
                "$tmp/private/approvals/{$postCommitRequest['requestId']}/request.json"), true, flags: JSON_THROW_ON_ERROR);
            check($postCommitState['status'] === 'executing'
                && $app->site->requestStatus($postCommitRequest['requestId'])['status'] === 'pending',
                'A failed post-commit approval write leaves the request reconcilable');
            $postCommitResult = $app->site->executeRequest($postCommitRequest['requestId']);
            check($postCommitResult['publicationId'] === $postCommitDraft['id']
                && $app->site->requestStatus($postCommitRequest['requestId'])['status'] === 'published',
                'Retry reconciles a committed publication after its approval-state write failed');
            rollbackApproved($app->site, $postCommitResult['publicationId']);
            unset($GLOBALS['committedPublicationState']);
        }
        $completed += 6;
        echo "PASS $name (13 workflow checks)\n";

        if (!$sameHost) {
            continue;
        }
        $originals = [];
        $changes = [];
        for ($i = 1; $i <= 13; ++$i) {
            $path = "archive-$i.json";
            $originals[$path] = "[$i]";
            file_put_contents("$tmp/site/$path", "[$i]");
            $changes[] = ['path' => $path, 'content' => "[$i,42]", 'expectedSha256' => hash('sha256', "[$i]")];
        }
        $app->site->configureSite(articleDirectory: '', editableFiles: array_keys($originals));
        $article = 'new-article/index.html';
        $html = '<!doctype html><html><head data-note="1 > 0"><title>Full article</title><meta property="og:image" content="/assets/cover.jpg">'
            . '<link rel="canonical" href="https://site.example.test/new-article/">'
            . '<link rel="stylesheet" href="../assets/notes.css"><script type="application/ld+json">{"datePublished":"2026-11-21"}</script>'
            . '</head><body><nav><a href="#contents">Contents</a><a href=\'#notes\'>Notes</a><area href=#map><a href=#>Top</a>'
            . '<a href="related.html#more">Related</a></nav><article id="contents"><time datetime="2026-11-21">21 November</time>'
            . '<p>{{title}}</p><p data-href="#unchanged">Text href="#not-an-attribute"</p></article></body></html>';
        rejected(fn () => $app->site->createPreview($article, 'Ambiguous', 'Body', html: $html), 'either');
        rejected(fn () => $app->site->createPreview($article, html: '<html><head></head><body><?php ?></body></html>'), 'Server-side');
        $limitDraft = $app->site->createPreview($article, html: $html);
        rejected(fn () => publishApproved($app->site, $limitDraft['id'], $limitDraft['revision'], $changes), '12');
        $tooLarge = $changes[0];
        $tooLarge['content'] = '[' . str_repeat(' ', 4096) . ']';
        rejected(fn () => publishApproved($app->site, $limitDraft['id'], $limitDraft['revision'], [$tooLarge]), '4096');
        foreach (['../private/index.html', 'new-article/../index.html', 'new-article/%2e%2e/index.html'] as $badPath) {
            rejected(fn () => $app->site->createPreview($badPath, html: $html), 'path');
        }
        if (PHP_OS_FAMILY === 'Linux') {
            check(symlink("$tmp/private", "$tmp/site/escape"), 'Create Linux escape fixture');
            rejected(fn () => $app->site->createPreview('escape/nested/index.html', html: $html), 'Symbolic links');
        }
        $changes = array_slice($changes, 0, 12);
        $draft = $tool('create_preview', ['articlePath' => $article, 'html' => $html]);
        check(!is_dir("$tmp/site/new-article"), 'Full HTML preview does not create the public slug directory');
        check($draft['articleUrl'] === 'https://site.example.test/new-article/', 'Directory index returns a trailing-slash article URL');
        $previewPath = parse_url($draft['previewUrl'], PHP_URL_PATH);
        $revisedHtml = str_replace('Full article', 'Revised full article', $html);
        $revised = $tool('update_preview', ['id' => $draft['id'], 'html' => $revisedHtml]);
        check($revised['revision'] !== $draft['revision'] && $revised['previewUrl'] === $draft['previewUrl'], 'Full HTML can be revised at the same URL');
        check($request('GET', "$previewPath/changes")->getStatusCode() === 200, 'Random changes URL needs no separate credential');
        $preview = $request('GET', $previewPath);
        check($preview->getStatusCode() === 200
            && str_contains($preview->getHeaderLine('Content-Security-Policy'), 'sandbox')
            && str_contains((string) $preview->getBody(), '<head data-note="1 > 0"><base href="https://site.example.test/new-article/">')
            && str_contains((string) $preview->getBody(), 'href="' . $draft['previewUrl'] . '#contents"')
            && str_contains((string) $preview->getBody(), "href='" . $draft['previewUrl'] . "#notes'")
            && str_contains((string) $preview->getBody(), 'href=' . $draft['previewUrl'] . '#map')
            && str_contains((string) $preview->getBody(), 'href=' . $draft['previewUrl'] . '#>Top</a>')
            && str_contains((string) $preview->getBody(), 'href="related.html#more"')
            && str_contains((string) $preview->getBody(), 'data-href="#unchanged"')
            && str_contains((string) $preview->getBody(), 'Text href="#not-an-attribute"')
            && str_contains((string) $preview->getBody(), 'property="og:image"')
            && str_contains((string) $preview->getBody(), 'application/ld+json'), 'Mounted preview preserves full HTML and resolves site assets');
        $proposal = json_decode((string) $request('GET', "$previewPath/changes")->getBody(), true, flags: JSON_THROW_ON_ERROR);
        check($proposal['files'][0]['proposed'] === $revisedHtml && $proposal['revision'] === $revised['revision'], 'Review contains exact HTML bytes and revision');
        if (PHP_OS_FAMILY === 'Linux') {
            check(symlink("$tmp/private", "$tmp/site/new-article"), 'Swap in Linux symlink after previewing');
            rejected(fn () => publishApproved($app->site, $draft['id'], $revised['revision'], $changes), 'Symbolic links');
            check(!file_exists("$tmp/private/index.html"), 'Publish cannot escape through a new symlink');
            unlink("$tmp/site/new-article");
        }
        $GLOBALS['failRename'] = 'archive-2.json';
        $GLOBALS['articleBeforeFailure'] = "$tmp/site/$article";
        rejected(fn () => publishApproved($app->site, $draft['id'], $revised['revision'], $changes), 'restored');
        check($GLOBALS['failRename'] === null && $GLOBALS['sawAppliedArticle'], 'Failure happened after the directory index was installed');
        check(!is_dir("$tmp/site/new-article") && file_get_contents("$tmp/site/archive-1.json") === '[1]', 'Failed publish cleans up the index directory and restores earlier files');

        // Save the real journal that existed immediately before mkdir.
        $GLOBALS['captureBeforeMkdir'] = str_replace('\\', '/', "$tmp/site/new-article");
        $GLOBALS['pendingPath'] = "$tmp/private/pending.json";
        rejected(fn () => publishApproved($app->site, $draft['id'], $revised['revision'], $changes), 'restored');
        check(is_string($GLOBALS['capturedJournal'] ?? null), 'Captured pending journal before directory creation');
        $probe = $app->site->createPreview('recovery-probe.html', html: $html);
        $probeRequest = $app->site->requestPublication($probe['id'], $probe['revision']);
        $app->site->updatePreview($probe['id'], html: str_replace('Full article', 'Changed probe', $html));
        mkdir("$tmp/site/new-article");
        file_put_contents("$tmp/private/pending.json", $GLOBALS['capturedJournal']);
        rejected(fn () => $app->site->requestPublication($draft['id'], $draft['revision']), 'needs recovery');
        rejected(fn () => $app->site->executeRequest($probeRequest['requestId']), 'stale');
        check(is_dir("$tmp/site/new-article"), 'Recovery preserves an empty directory it did not create');
        rmdir("$tmp/site/new-article");

        // Simulate a process stopping after it recorded the directory, before installing the file.
        $probeTwo = $app->site->createPreview('recovery-probe-two.html', html: $html);
        $probeTwoRequest = $app->site->requestPublication($probeTwo['id'], $probeTwo['revision']);
        $app->site->updatePreview($probeTwo['id'], html: str_replace('Full article', 'Changed probe two', $html));
        mkdir("$tmp/site/new-article");
        $directory = stat("$tmp/site/new-article");
        $staged = $app->site->preview($draft['id']);
        file_put_contents("$tmp/private/pending.json", json_encode([
            'id' => $draft['id'], 'status' => 'published', 'files' => $staged['files'],
            'directories' => ['new-article' => [$directory['dev'], $directory['ino']]],
        ], JSON_THROW_ON_ERROR));
        rejected(fn () => $app->site->createPreview('different/index.html', html: $html), 'recovery');
        check(is_dir("$tmp/site/new-article") && !is_dir("$tmp/site/different"), 'Staging a preview cannot perform public recovery writes');
        rejected(fn () => $app->site->executeRequest($probeTwoRequest['requestId']), 'stale');
        check(!is_dir("$tmp/site/new-article") && !file_exists("$tmp/private/pending.json"), 'Interrupted publication removes its empty slug on recovery');

        $published = $publishTool(['id' => $draft['id'], 'revision' => $revised['revision'], 'replacements' => $changes]);
        check(count($published['paths']) === 13 && file_get_contents("$tmp/site/$article") === $revisedHtml
            && file_get_contents("$tmp/site/archive-12.json") === '[12,42]', 'Publishes exact HTML and all 12 static replacements');
        $rollbackTool($published['publicationId']);
        check(!is_dir("$tmp/site/new-article") && file_get_contents("$tmp/site/archive-12.json") === '[12]', 'Rollback removes the newly created empty root slug and restores listings');

        $other = $tool('create_preview', ['articlePath' => 'sections/second/index.html', 'html' => $html]);
        $otherPublished = $publishTool(['id' => $other['id'], 'revision' => $other['revision']]);
        file_put_contents("$tmp/site/sections/second/unrelated.txt", 'keep this');
        $rollbackTool($otherPublished['publicationId']);
        check(!file_exists("$tmp/site/sections/second/index.html")
            && file_get_contents("$tmp/site/sections/second/unrelated.txt") === 'keep this', 'Rollback preserves unrelated content in directories it created');

        $preexisting = $tool('create_preview', ['articlePath' => 'existing/index.html', 'html' => $html]);
        mkdir("$tmp/site/existing");
        $preexistingPublished = $publishTool(['id' => $preexisting['id'], 'revision' => $preexisting['revision']]);
        $rollbackTool($preexistingPublished['publicationId']);
        check(is_dir("$tmp/site/existing") && !file_exists("$tmp/site/existing/index.html"), 'Rollback keeps a directory already present at publication');

        $nested = $tool('create_preview', ['articlePath' => '2026/new-entry/index.html', 'html' => $html]);
        $nestedPublished = $publishTool(['id' => $nested['id'], 'revision' => $nested['revision']]);
        $cleanupProbe = $app->site->createPreview('cleanup-probe.html', html: $html);
        $cleanupProbeRequest = $app->site->requestPublication($cleanupProbe['id'], $cleanupProbe['revision']);
        $app->site->updatePreview($cleanupProbe['id'], html: str_replace('Full article', 'Changed cleanup probe', $html));
        $GLOBALS['failRmdir'] = str_replace('\\', '/', "$tmp/site/2026/new-entry");
        $rolledBack = $rollbackTool($nestedPublished['publicationId']);
        check($rolledBack['cleanupPending'] && !file_exists("$tmp/site/2026/new-entry/index.html"), 'Cleanup failure reports that file changes committed');
        rejected(fn () => $app->site->executeRequest($cleanupProbeRequest['requestId']), 'stale');
        rejected(fn () => rollbackApproved($app->site, $nested['id']), 'No active publication');
        check(!is_dir("$tmp/site/2026"), 'Rollback removes all newly created empty directories, including numeric slugs');

        $swapped = $tool('create_preview', ['articlePath' => 'swapped/index.html', 'html' => $html]);
        $swappedPublished = $publishTool(['id' => $swapped['id'], 'revision' => $swapped['revision']]);
        rename("$tmp/site/swapped", "$tmp/site/moved");
        mkdir("$tmp/site/swapped");
        file_put_contents("$tmp/site/swapped/index.html", $html);
        rejected(fn () => rollbackApproved($app->site, $swappedPublished['publicationId']), 'directory changed');
        check(file_get_contents("$tmp/site/swapped/index.html") === $html, 'Rollback leaves article in a replaced directory alone');

        mkdir("$tmp/large-site");
        mkdir("$tmp/large-private");
        $largeOriginal = json_encode(['items' => str_repeat('x', 300000)], JSON_THROW_ON_ERROR);
        $largeReplacement = json_encode(['items' => str_repeat('y', 300000)], JSON_THROW_ON_ERROR);
        file_put_contents("$tmp/large-site/search.json", $largeOriginal);
        $largeSettings = [
            'site_root' => "$tmp/large-site", 'state_dir' => "$tmp/large-private",
            'max_publication_bytes' => 700000,
        ];
        rejected(fn () => (new Site($largeSettings))->readFile('search.json'), '262144');
        rejected(fn () => new Site($largeSettings + ['max_file_bytes' => 0]), 'max_file_bytes');
        rejected(fn () => new Site($largeSettings + ['max_file_bytes' => 2097153]), 'max_file_bytes');
        rejected(fn () => new Site($largeSettings + ['max_approval_bytes' => 134217729]), 'max_approval_bytes');
        $largeApp = new App($largeSettings + ['max_file_bytes' => 400000] + $settings);
        $largeSite = $largeApp->site;
        $largeBefore = $largeSite->readFile('search.json');
        $largeSite->configureSite(articleDirectory: '', editableFiles: ['search.json']);
        $largeDraft = $largeSite->createPreview('large.html', html: '<!doctype html><html><head><title>Large</title></head><body>Index</body></html>');
        $largePublished = publishApproved($largeSite, $largeDraft['id'], $largeDraft['revision'], [[
            'path' => 'search.json', 'content' => $largeReplacement, 'expectedSha256' => $largeBefore['sha256'],
        ]]);
        check(count($largePublished['paths']) === 2 && file_get_contents("$tmp/large-site/search.json") === $largeReplacement,
            'Configurable per-file limit supports a large static search index');
        $largeRollback = $largeSite->requestRollback($largePublished['publicationId']);
        $largeReview = "$serviceUrl$mount/review/{$largeRollback['requestId']}";
        $review = $largeApp->handle(new ServerRequest('GET', $largeReview));
        $reviewBody = (string) $review->getBody();
        check($review->getStatusCode() === 200 && strlen($reviewBody) < 50000
            && str_contains($reviewBody, 'excerpt truncated; use the complete source link')
            && str_contains($reviewBody, 'Open complete previous source')
            && str_contains($reviewBody, 'Open complete proposed source'),
            'Rollback review bounds inline excerpts for a large replacement and links both complete sources'
            . ' (HTTP ' . $review->getStatusCode() . ', ' . strlen($reviewBody) . ' bytes)');
        foreach (['before' => $largeReplacement, 'after' => $largeOriginal] as $side => $expected) {
            $source = $largeApp->handle(new ServerRequest('GET', "$largeReview/text/0/$side"));
            check($source->getStatusCode() === 200 && (string) $source->getBody() === $expected,
                "Rollback review serves the exact $side snapshot");
        }
        check(file_get_contents("$tmp/large-site/search.json") === $largeReplacement,
            'Reading the rollback review and its source links does not change public files');
        echo "PASS directory-index, full HTML, same-host routing, publication limits and bounded rollback review\n";
    } finally {
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($tmp);
    }
}

if (extension_loaded('gd')) {
    $image = imagecreatetruecolor(2, 2);
    imagefilledrectangle($image, 0, 0, 1, 1, imagecolorallocate($image, 20, 40, 60));
    ob_start();
    imagejpeg($image, null, 90);
    $jpeg = ob_get_clean() . "EXIF-TRAILING-PAYLOAD";
    $processor = new ImageProcessor();
    $normalizedJpeg = $processor->normalize($jpeg);
    check($normalizedJpeg['mime'] === 'image/jpeg' && $normalizedJpeg['extension'] === 'jpg'
        && $normalizedJpeg['width'] === 2 && $normalizedJpeg['height'] === 2
        && !str_contains($normalizedJpeg['bytes'], 'EXIF-TRAILING-PAYLOAD')
        && $normalizedJpeg['sha256'] === hash('sha256', $normalizedJpeg['bytes']),
        'JPEG is decoded, metadata-stripped, re-encoded and hashed');

    $transparent = imagecreatetruecolor(2, 2);
    imagealphablending($transparent, false);
    imagesavealpha($transparent, true);
    imagefilledrectangle($transparent, 0, 0, 1, 1, imagecolorallocatealpha($transparent, 0, 0, 0, 127));
    ob_start();
    imagepng($transparent);
    $png = ob_get_clean();
    $normalizedPng = $processor->normalize($png);
    $decodedPng = imagecreatefromstring($normalizedPng['bytes']);
    check($normalizedPng['mime'] === 'image/png' && (imagecolorat($decodedPng, 0, 0) & 0x7F000000) !== 0,
        'PNG normalization preserves transparency');

    ob_start();
    imagewebp($transparent);
    $webp = ob_get_clean();
    $normalizedWebp = $processor->normalize($webp);
    check($normalizedWebp['mime'] === 'image/webp' && $normalizedWebp['extension'] === 'webp',
        'WebP is decoded and re-encoded');
    rejected(fn () => (new ImageProcessor(maxBytes: 10))->normalize($jpeg), 'bytes');
    rejected(fn () => (new ImageProcessor(maxPixels: 3))->normalize($png), 'pixels');
    rejected(fn () => $processor->normalize('<svg><script>alert(1)</script></svg>'), 'JPEG, PNG or WebP');
    rejected(fn () => $processor->normalize(substr($png, 0, 12)), 'malformed');
    echo "PASS bounded JPEG, PNG and WebP normalization\n";
}

$publicResolver = static fn (string $host): array => ['93.184.216.34'];
$pinnedTransport = static fn (string $url, string $host, string $ip, int $maxBytes): array => [
    'status' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => "pinned:$host:$ip",
];
$downloader = new ImageDownloader(['files.example.test'], 1024, $publicResolver, $pinnedTransport);
check($downloader->download('https://files.example.test/image.png') === 'pinned:files.example.test:93.184.216.34',
    'Downloader validates the hostname and passes one pinned public address to transport');
foreach ([
    'sediment://opaque-reference' => 'scheme_not_https',
    '/mnt/data/image.png' => 'scheme_missing',
    'https:/image.png' => 'hostname_missing',
    'https://person:credential@files.example.test/image.png' => 'userinfo_present',
    'https://files.example.test/image.png#pointer' => 'fragment_present',
    'https://files.example.test:8443/image.png' => 'port_not_443',
    'https://files.example.test:0443/image.png' => 'noncanonical_port',
    'https://files%2eexample.test/image.png' => 'invalid_https_authority',
    'https://assets.example.test/image.png' => 'hostname_not_allowlisted',
] as $url => $reason) {
    check($downloader->inspectUrl($url)['rejection'] === $reason, "URL admission diagnostic should report $reason");
}
check($downloader->inspectUrl('https://files.example.test/image.png?signature=temporary')['rejection'] === null,
    'URL admission accepts the established exact host and a signed query');
check($downloader->download('HTTPS://files.example.test?variant=small') === 'pinned:files.example.test:93.184.216.34',
    'Downloader accepts a query only after an exact validated HTTPS authority');
foreach ([
    'http://files.example.test/image.png', 'https://user@files.example.test/image.png',
    'https://other.example.test/image.png', 'https://127.0.0.1/image.png',
    'https://files%2eexample.test/image.png', 'https://fíles.example.test/image.png',
    'https://files.example.test\\@127.0.0.1/image.png',
] as $unsafeUrl) {
    rejected(fn () => $downloader->download($unsafeUrl), 'download URL');
}
rejected(fn () => (new ImageDownloader(['files.example.test'], 1024,
    static fn (): array => ['93.184.216.34', '10.0.0.1'], $pinnedTransport))->download('https://files.example.test/image.png'), 'unsafe');
foreach (['100.64.0.1', '198.18.0.1', '192.0.2.1', '192.88.99.1', '169.254.169.254', '224.0.0.1', '239.255.255.250',
    '::ffff:127.0.0.1', '64:ff9b:1::1', '2001:db8::1', '2002::1', '3fff:fff::1', '5f00::1', 'fec0::1', 'ff02::1'] as $unsafeAddress) {
    rejected(fn () => (new ImageDownloader(['files.example.test'], 1024,
        static fn (): array => ['93.184.216.34', $unsafeAddress], $pinnedTransport))
        ->download('https://files.example.test/image.png'), 'unsafe');
}
rejected(fn () => (new ImageDownloader(['0x7f000001'], 1024, $publicResolver, $pinnedTransport))
    ->download('https://0x7f000001/image.png'), 'allowed HTTPS host');
check((new ImageDownloader(['files.example.test'], 1024,
    static fn (): array => ['2606:4700:4700::1111'], $pinnedTransport))
    ->download('https://files.example.test/image.png') === 'pinned:files.example.test:2606:4700:4700::1111',
    'Downloader accepts a globally routable unicast IPv6 address');
rejected(fn () => (new ImageDownloader(['files.example.test'], 1024, $publicResolver,
    static fn (): array => ['status' => 302, 'headers' => ['location' => 'https://127.0.0.1/'], 'body' => '']))
    ->download('https://files.example.test/image.png'), 'redirect');
rejected(fn () => (new ImageDownloader(['files.example.test'], 4, $publicResolver,
    static fn (): array => ['status' => 200, 'headers' => [], 'body' => '12345']))
    ->download('https://files.example.test/image.png'), 'bytes');
if (extension_loaded('curl')) {
    $GLOBALS['rejectImageCurlOptions'] = true;
    try {
        rejected(fn () => (new ImageDownloader(['files.example.test'], 1024, $publicResolver))
            ->download('https://files.example.test/image.png'), 'configured safely');
    } finally {
        unset($GLOBALS['rejectImageCurlOptions']);
    }
    echo "PASS downloader stops when cURL cannot apply security options\n";
}
echo "PASS SSRF-resistant bounded image downloader\n";

echo "$completed workflow checks passed.\n";
