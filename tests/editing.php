<?php
declare(strict_types=1);

namespace StaticMate {
    function file_get_contents(string $filename, ...$arguments): string|false
    {
        if (isset($GLOBALS['osjReadPaths'])) {
            $GLOBALS['osjReadPaths'][] = str_replace('\\', '/', $filename);
        }
        return \file_get_contents($filename, ...$arguments);
    }

    function rename(string $from, string $to): bool
    {
        if (($GLOBALS['editFailDestination'] ?? '') === str_replace('\\', '/', $to)) {
            $GLOBALS['editFailDestination'] = null;
            $GLOBALS['editSawArticle'] = file_get_contents($GLOBALS['editArticleFile']);
            return false;
        }
        if (PHP_OS_FAMILY === 'Windows' && is_file($to) && !\unlink($to)) { return false; }
        return \rename($from, $to);
    }
    function link(string $target, string $link): bool
    {
        return PHP_OS_FAMILY === 'Windows' ? \copy($target, $link) : \link($target, $link);
    }
}

namespace {
use StaticMate\App;
use StaticMate\ArticleEditing;
use StaticMate\Problem;
use Nyholm\Psr7\ServerRequest;

require dirname(__DIR__) . '/vendor/autoload.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}
function refuse(callable $action, string $fragment): void
{
    try { $action(); } catch (Problem $e) {
        expect(str_contains($e->getMessage(), $fragment), $e->getMessage()); return;
    }
    throw new RuntimeException('Expected rejection: ' . $fragment);
}
function writeFixture(string $root, string $path, string $content): void
{
    if (!is_dir(dirname("$root/$path"))) { mkdir(dirname("$root/$path"), 0755, true); }
    file_put_contents("$root/$path", $content);
}
function snapshot(string $root): array
{
    clearstatcache();
    $result = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile()) { $result[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = file_get_contents($file->getPathname()); }
    }
    ksort($result); return $result;
}

$tmp = dirname(__DIR__) . '/.test-edit-' . bin2hex(random_bytes(8));
mkdir($tmp); mkdir("$tmp/site"); mkdir("$tmp/private"); mkdir("$tmp/site/assets", 0755); mkdir("$tmp/site/assets/images");
try {
    $root = "$tmp/site";
    $path = 'build-diary/moving-old-stack-journal-away-from-wordpress-part-4-sharing-staticmate/index.html';
    $url = '/' . substr($path, 0, -10);
    $full = 'https://oldstackjournal.com' . $url;
    // Model the migrated WordPress template, including nested/custom content.
    $body = '<div id="toc"><h2>Contents</h2><a href="#old">Old section</a></div>'
        . '<h2 id="old">Old heading</h2><p>A small typo and a <a href="https://example.test/">link</a>.</p>'
        . '<pre><code>&lt;?php echo "kept"; ?&gt;</code></pre><div class="custom"><div>Nested HTML</div></div>';
    $original = '<!doctype html><html lang="en-NZ"><head><meta charset="utf-8"><title>Part 4 &#8211; Old Stack Journal</title>'
        . '<meta name="description" content="Original summary"><link rel="canonical" href="' . $full . '" />'
        . '<meta property="article:published_time" content="2020-01-02T09:00:00+13:00">'
        . '<script type="application/ld+json">' . json_encode(['@context' => 'https://schema.org', '@graph' => [
            ['@type' => 'BlogPosting', '@id' => $full . '#article', 'url' => $full, 'identifier' => 412,
                'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $full],
                'datePublished' => '2020-01-02T09:00:00+13:00', 'dateModified' => '2020-01-02T09:00:00+13:00',
                'author' => ['@type' => 'Person', '@id' => '#lars', 'name' => 'Lars Jansen'], 'headline' => 'Part 4'],
            ['@type' => 'BreadcrumbList', '@id' => '#breadcrumb', 'itemListElement' => []],
        ]], JSON_UNESCAPED_SLASHES) . '</script></head><body class="single postid-412">'
        . '<header class="site-header">Existing navigation</header><main id="main-content" class="site-main">'
        . '<div class="osj-container post-layout"><main class="post-main" id="primary"><article id="post-412" class="post category-build-diary tag-staticmate"><header class="entry-header"><h1 class="entry-title">Part 4</h1>'
        . '<div class="entry-meta">By <a href="/author/larsborg/" rel="author">Lars Jansen</a><time datetime="2020-01-02T09:00:00+13:00">2 January 2020</time></div></header>'
        . '<div class="entry-content">' . $body . '</div></article></main><aside class="post-sidebar">Newsletter</aside></div></main>'
        . '<section class="related-posts"><a href="/build-diary/part-3/">Part 3</a></section><footer class="site-footer">Existing footer</footer></body></html>';

    // Production Part 4 has a typed WebPage identity reference inside BlogPosting.
    // Exercise both a standalone posting and JSON-LD @graph documents. A separate
    // full WebPage definition must still receive legitimate metadata updates.
    $posting = json_decode(ArticleEditing::value($original, '//script[@type="application/ld+json"]'), true, flags: JSON_THROW_ON_ERROR)['@graph'][0];
    $page = ['@type' => 'WebPage', '@id' => $full, 'url' => $full, 'datePublished' => $posting['datePublished']];
    $reference = $posting['mainEntityOfPage'];
    $fixtureImage = ['path' => 'assets/images/identity-fixture.webp', 'width' => 4, 'height' => 3, 'mime' => 'image/webp'];
    foreach ([$posting, ['@context' => 'https://schema.org', '@graph' => [$posting, $page]]] as $schemaDocument) {
        $fixture = preg_replace_callback('~(<script type="application/ld\\+json">).*?(</script>)~s',
            static fn ($m) => $m[1] . json_encode($schemaDocument, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . $m[2], $original);
        $featured = ArticleEditing::featured($fixture, $fixtureImage, 'Featured image', 'https://oldstackjournal.com');
        ArticleEditing::preserveIdentity($fixture, $featured);
        $modified = ArticleEditing::modified($featured);
        ArticleEditing::preserveIdentity($fixture, $modified);
        $metadata = ArticleEditing::metadata($modified, ['title' => 'Revised title', 'description' => 'Revised description']);
        ArticleEditing::preserveIdentity($fixture, $metadata);
        $decoded = json_decode(ArticleEditing::value($metadata, '//script[@type="application/ld+json"]'), true, flags: JSON_THROW_ON_ERROR);
        $updatedPosting = $decoded['@graph'][0] ?? $decoded;
        expect($updatedPosting['mainEntityOfPage'] === $reference, 'Schema editing mutated the complete mainEntityOfPage identity reference');
        expect($updatedPosting['image']['url'] === 'https://oldstackjournal.com/assets/images/identity-fixture.webp'
            && $updatedPosting['dateModified'] !== $posting['dateModified'] && $updatedPosting['headline'] === 'Revised title',
            'Posting image/modification date/metadata did not update');
        if (isset($decoded['@graph'])) {
            expect($decoded['@graph'][1]['image'] === $updatedPosting['image']
                && $decoded['@graph'][1]['dateModified'] === $updatedPosting['dateModified'],
                'Independent WebPage definition stopped receiving updates');
        }
        $removed = ArticleEditing::featured($metadata, null, '', 'https://oldstackjournal.com');
        ArticleEditing::preserveIdentity($fixture, $removed);
        $decoded = json_decode(ArticleEditing::value($removed, '//script[@type="application/ld+json"]'), true, flags: JSON_THROW_ON_ERROR);
        $updatedPosting = $decoded['@graph'][0] ?? $decoded;
        expect($updatedPosting['mainEntityOfPage'] === $reference && !isset($updatedPosting['image']), 'Removing the image changed identity or kept its image');
        foreach (['@id' => $full . 'changed/', '@type' => 'Article', 'description' => 'Changed identity reference'] as $key => $value) {
            $tampered = ArticleEditing::schema($metadata, static function ($node) use ($key, $value) {
                if (isset($node['mainEntityOfPage'])) { $node['mainEntityOfPage'][$key] = $value; }
                return $node;
            });
            refuse(fn () => ArticleEditing::preserveIdentity($fixture, $tampered), 'preserve');
        }
    }
    // A field is an opaque identity subtree only when its enclosing node is
    // actually identity-checked. Keep detecting nested article identities elsewhere.
    $wrapped = preg_replace_callback('~(<script type="application/ld\\+json">).*?(</script>)~s',
        static fn ($m) => $m[1] . json_encode(['@type' => 'CreativeWork', 'author' => $posting], JSON_THROW_ON_ERROR) . $m[2], $original);
    $tampered = ArticleEditing::schema($wrapped, static fn ($node) => array_replace($node, ['@id' => $full . 'changed/']));
    refuse(fn () => ArticleEditing::preserveIdentity($wrapped, $tampered), 'preserve');
    echo "PASS nested WebPage identity references survive featured/modified/metadata edits; identity tampering still rejected\n";
    writeFixture($root, $path, $original);
    $card = '<article class="timeline-item post"><time datetime="2020-01-02T09:00:00+13:00">2 Jan 2020</time><h2 class="timeline-title"><a href="' . $url . '">Part 4</a></h2><p class="timeline-excerpt">Original summary</p></article>';
    $newer = '<article class="timeline-item post"><time datetime="2026-12-01T00:00:00+00:00">1 Dec 2026</time><h2 class="timeline-title"><a href="/build-diary/newer/">Newer article</a></h2></article>';
    $listing = '<!doctype html><html><head><title>Archive</title></head><body><div class="timeline-list">' . $newer . "\n" . $card . '</div></body></html>';
    $archives = ['index.html', 'build-diary/index.html', 'author/larsborg/index.html', 'tag/staticmate/index.html', 'page/2/index.html'];
    foreach ($archives as $file) {
        writeFixture($root, $file, $file === 'index.html' ? str_replace($card, '', $listing)
            : ($file === 'page/2/index.html' ? str_replace($newer, '', $listing) : $listing));
    }
    writeFixture($root, 'feed/index.xml', '<rss xmlns:content="http://purl.org/rss/1.0/modules/content/" version="2.0"><channel><item><title>Part 4</title><link>' . $full . '</link><guid isPermaLink="false">original-id-412</guid><pubDate>Wed, 01 Jan 2020 20:00:00 +0000</pubDate><description>Original summary</description><content:encoded><![CDATA[' . $body . ']]></content:encoded></item></channel></rss>');
    writeFixture($root, 'wp-sitemap-posts-post-1.xml', '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>' . $full . '</loc><lastmod>2020-01-02</lastmod></url></urlset>');
    writeFixture($root, 'assets/data/osj-search-index-v1.json', json_encode(['version' => 1, 'articles' => [
        ['url' => '/build-diary/newer/', 'title' => 'Newer'], ['url' => $url, 'title' => 'Part 4', 'description' => 'Original summary', 'content' => 'Original content', 'legacyId' => 412],
    ]], JSON_THROW_ON_ERROR));
    $settings = ['site_root' => $root, 'state_dir' => "$tmp/private", 'site_url' => 'https://oldstackjournal.com',
        'service_url' => 'https://mate.example.test', 'mcp_token' => str_repeat('a', 64),
        'owner_password_hash' => password_hash('test-owner-password', PASSWORD_DEFAULT), 'site_profile' => 'osj',
        'max_file_bytes' => 2097152, 'max_publication_bytes' => 4194304, 'osj_template_article' => $path];
    $app = new App($settings);
    $editable = [...$archives, 'feed/index.xml', 'wp-sitemap-posts-post-1.xml', 'assets/data/osj-search-index-v1.json'];
    $app->site->configureSite(articleDirectory: '', editableFiles: $editable, imagesDirectory: 'assets/images');
    $request = static fn ($method, $endpoint, $headers = [], $data = null) => $app->handle(new ServerRequest($method,
        'https://mate.example.test' . $endpoint, $headers, $data, serverParams: ['REMOTE_ADDR' => '127.0.0.1']));
    $rpc = static function ($tool, $arguments) use ($request) {
        $response = $request('POST', '/mcp', ['Authorization' => 'Bearer ' . str_repeat('a', 64),
            'Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream'],
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]]));
        $text = (string) $response->getBody();
        if (str_starts_with($text, 'event:')) { preg_match('/data: (.*)/', $text, $m); $text = $m[1]; }
        $decoded = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        if (($decoded['error']['code'] ?? null) === -32602) { return ['isError' => true, 'schemaError' => $decoded['error']]; }
        expect(isset($decoded['result']), 'MCP failure: ' . $text);
        return $decoded['result'];
    };
    $tool = static function ($name, $arguments) use ($rpc) {
        $result = $rpc($name, $arguments);
        expect(!($result['isError'] ?? false), 'Tool failed: ' . json_encode($result));
        return $result['structuredContent'];
    };
    $approve = static function ($id) use ($request) {
        $review = $request('GET', '/review/' . $id);
        $html = (string) $review->getBody();
        expect(preg_match('/name="csrf" value="([^"]+)"/', $html, $csrf) === 1, 'Approval CSRF missing');
        $cookie = explode(';', $review->getHeaderLine('Set-Cookie'))[0];
        $post = (new ServerRequest('POST', 'https://mate.example.test/review/' . $id,
            ['Cookie' => $cookie, 'Origin' => 'https://mate.example.test', 'Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['csrf' => $csrf[1], 'password' => 'test-owner-password']),
            serverParams: ['REMOTE_ADDR' => '127.0.0.1']));
        $response = $GLOBALS['editingApp']->handle($post);
        expect($response->getStatusCode() === 200, 'Browser approval failed: ' . (string) $response->getBody());
    };
    $GLOBALS['editingApp'] = $app;
    $baseline = snapshot($root);
    expect($request('POST', '/mcp')->getStatusCode() === 401, 'Anonymous MCP write accepted');
    $draft = $tool('edit_article', ['articlePath' => $path]);
    expect($draft['content'] === $original && $draft['originalSha256'] === hash('sha256', $original), 'Opening changed original bytes/hash');
    expect(isset($draft['previewUrl'], $draft['articleUrl'], $draft['revision']), 'Editing URLs missing');
    expect(snapshot($root) === $baseline, 'Opening wrote public files');
    refuse(fn () => $app->site->requestPublication($draft['id'], $draft['revision']), 'no changes');
    foreach (['../config.json', 'index.html', 'build-diary/index.html', 'build-diary/missing/index.html', 'assets/images/x.webp'] as $invalid) {
        expect($rpc('edit_article', ['articlePath' => $invalid])['isError'] ?? false, 'Invalid article accepted: ' . $invalid);
    }
    refuse(fn () => $app->site->createPreview($path, html: $original), 'already exists');
    $changed = $tool('update_preview', ['id' => $draft['id'], 'patches' => [['find' => 'small typo', 'replace' => 'small correction']]]);
    expect(ArticleEditing::content($changed['content']) === str_replace('small typo', 'small correction', $body), 'Targeted patch stripped custom content');
    expect($changed['revision'] !== $draft['revision'], 'Revision did not change');
    refuse(fn () => $app->site->requestPublication($draft['id'], $draft['revision']), 'stale');
    refuse(fn () => $app->site->updatePreview($draft['id'], patches: [['find' => 'missing text', 'replace' => 'x']]), 'exactly once');
    refuse(fn () => $app->site->updatePreview($draft['id'], html: str_replace('2020-01-02T09:00:00+13:00', '2026-12-05T00:00:00+00:00', $original)), 'preserve');
    refuse(fn () => $app->site->updatePreview($draft['id'], html: str_replace('post-412', 'post-413', str_replace('"identifier":412', '"identifier":413', $original))), 'preserve');
    $changed = $tool('update_preview', ['id' => $draft['id'], 'metadata' => ['title' => 'Part 4 updated', 'description' => 'Updated summary']]);
    expect(str_contains($changed['content'], 'og:title') && str_contains($changed['content'], 'twitter:description'), 'Social metadata missing');
    expect(str_contains($changed['content'], 'id="post-412"') && str_contains($changed['content'], 'original') === false, 'Article identity changed');
    $publication = $tool('request_publication', ['id' => $draft['id'], 'revision' => $changed['revision']]);
    expect(snapshot($root) === $baseline, 'Publication request wrote public files');
    $review = (string) $request('GET', '/review/' . $publication['requestId'])->getBody();
    expect(str_contains($review, 'update to existing article') && str_contains($review, 'Changed source region') && str_contains($review, $path), 'Review omits edit/diff/destination');
    $approve($publication['requestId']);
    $published = file_get_contents("$root/$path");
    expect($published === $changed['content'], 'Approved bytes differ');
    foreach ($archives as $file) {
        $archive = file_get_contents("$root/$file");
        if ($file === 'index.html') { expect($archive === $baseline[$file], 'Unaffected homepage was rewritten'); continue; }
        expect(substr_count($archive, $url) === 1, 'Archive duplicate: ' . $file);
        if (str_contains($archive, 'Newer article')) { expect(strpos($archive, 'Newer article') < strpos($archive, 'Part 4 updated'), 'Archive reordered: ' . $file); }
    }
    $feed = file_get_contents("$root/feed/index.xml");
    expect(substr_count($feed, '<item>') === 1 && str_contains($feed, 'original-id-412') && str_contains($feed, 'Wed, 01 Jan 2020'), 'RSS identity/order changed');
    $index = json_decode(file_get_contents("$root/assets/data/osj-search-index-v1.json"), true);
    expect(count($index['articles']) === 2 && $index['articles'][1]['legacyId'] === 412 && $index['articles'][1]['title'] === 'Part 4 updated', 'Search duplicate/identity loss');
    $rollback = $app->site->requestRollback($draft['id']); $approve($rollback['requestId']);
    expect(snapshot($root) === $baseline, 'Rollback did not restore exact original files');
    echo "PASS MCP legacy editing, metadata, immutable browser approval, listings, original identity and exact rollback\n";

    expect(extension_loaded('gd') && function_exists('imagewebp'), 'WebP acceptance requires GD');
    $image = imagecreatetruecolor(4, 3); ob_start(); imagewebp($image); $webp = ob_get_clean(); imagedestroy($image);
    $draft = $tool('edit_article', ['articlePath' => $path]);
    $upload = $tool('upload_image', ['id' => $draft['id'], 'base64' => base64_encode($webp)]);
    $feature = $tool('update_preview', ['id' => $draft['id'], 'featuredImage' => ['imageId' => $upload['imageId'], 'alt' => 'The StaticMate publishing workflow']]);
    expect(ArticleEditing::content($feature['content']) === $body, 'Featured image rewrote article content');
    expect(str_contains($feature['content'], '<div class="featured-image">') && str_contains($feature['content'], 'og:image:type') && str_contains($feature['content'], 'twitter:image') && str_contains($feature['content'], 'ImageObject'), 'Featured convention/social/schema missing');
    $preview = (string) $request('GET', parse_url($draft['previewUrl'], PHP_URL_PATH))->getBody();
    expect(str_contains($preview, '/asset/' . $upload['imageId']) && !str_contains($feature['content'], '/preview/'), 'Private/public image URL mismatch');
    expect($request('GET', '/preview/' . $draft['id'] . '/asset/' . $upload['imageId'])->getStatusCode() === 200, 'Staged image unavailable');
    // Keep this preview/image and exercise publication against a realistic large
    // export: hundreds of tags, category pagination, guest authors and media.
    $unrelatedListing = str_replace($card, '', $listing);
    $unrelatedBases = [];
    for ($n = 1; $n <= 240; ++$n) { $unrelatedBases[] = 'tag/unrelated-' . $n; }
    for ($n = 1; $n <= 5; ++$n) { $unrelatedBases[] = 'author/guest-' . $n; }
    array_push($unrelatedBases, 'ai-assisted-building', 'how-tos-guides',
        'simple-stack-web-dev', 'vibe-coding', 'wordpress-plugins');
    foreach ($unrelatedBases as $base) {
        writeFixture($root, $base . '/index.html', $unrelatedListing);
        writeFixture($root, $base . '/page/2/index.html', $unrelatedListing);
    }
    writeFixture($root, 'wp-content/uploads/2020/01/existing-image.webp', $webp);
    $baseline = snapshot($root);
    refuse(fn () => $app->site->requestPublication($draft['id'], $feature['revision']), 'Select every');
    $reopenedApp = new App($settings);
    expect($reopenedApp->site->preview($draft['id'])['revision'] === $feature['revision']
        && $reopenedApp->site->listImages($draft['id'])['images'][0]['imageId'] === $upload['imageId'],
        'Existing preview or staged image was invalidated when reopening private state');
    $GLOBALS['osjReadPaths'] = [];
    $publication = $tool('request_publication', ['id' => $draft['id'], 'revision' => $feature['revision'], 'imageIds' => [$upload['imageId']]]);
    $readPaths = $GLOBALS['osjReadPaths'];
    unset($GLOBALS['osjReadPaths']);
    foreach ($unrelatedBases as $base) {
        expect(!array_filter($readPaths, static fn ($file) => str_starts_with($file, str_replace('\\', '/', $root) . '/' . $base . '/')),
            'Featured-only request read an unrelated archive: ' . $base);
    }
    expect(array_intersect($archives, $publication['paths']) === [], 'Featured image rewrote unchanged text-only listings');
    expect(snapshot($root) === $baseline, 'Featured image published before approval');
    $approve($publication['requestId']);
    ArticleEditing::preserveIdentity($original, file_get_contents("$root/$path"));
    $sitemapDoc = new DOMDocument();
    expect($sitemapDoc->loadXML(file_get_contents("$root/wp-sitemap-posts-post-1.xml"), LIBXML_NONET), 'Published sitemap is invalid');
    $lastmod = (new DOMXPath($sitemapDoc))->evaluate('string(//*[local-name()="lastmod"])');
    expect($lastmod === ArticleEditing::value($feature['content'], '//meta[@property="article:modified_time"]/@content'),
        'Featured-only publication did not update sitemap modification date');
    foreach ($unrelatedBases as $base) {
        foreach (['index.html', 'page/2/index.html'] as $suffix) {
            expect(file_get_contents("$root/$base/$suffix") === $baseline["$base/$suffix"], 'Featured-only publication changed an unrelated archive');
        }
    }
    expect(is_file("$root/" . $upload['path']) && ArticleEditing::content(file_get_contents("$root/$path")) === $body, 'WebP acceptance failed');
    $featureBaseline = snapshot($root);
    $remove = $app->site->editArticle($path);
    $removed = $app->site->updatePreview($remove['id'], removeFeaturedImage: true);
    $req = $app->site->requestPublication($remove['id'], $removed['revision']); $approve($req['requestId']);
    expect(is_file("$root/" . $upload['path']) && !str_contains(file_get_contents("$root/$path"), 'class="featured-image"'), 'Removing reference deleted shared image or kept visible feature');
    $undo = $app->site->requestRollback($remove['id']); $approve($undo['requestId']);
    expect(snapshot($root) === $featureBaseline, 'Removal rollback not exact');
    $replace = $app->site->editArticle($path);
    $upload2 = $tool('upload_image', ['id' => $replace['id'], 'base64' => base64_encode($webp)]);
    $replacement = $app->site->updatePreview($replace['id'], featuredImage: ['imageId' => $upload2['imageId'], 'alt' => 'Replacement']);
    $req = $app->site->requestPublication($replace['id'], $replacement['revision'], [$upload2['imageId']]); $approve($req['requestId']);
    expect(is_file("$root/" . $upload['path']) && is_file("$root/" . $upload2['path']), 'Replacing deleted old public image');
    $undo = $app->site->requestRollback($replace['id']); $approve($undo['requestId']);
    expect(snapshot($root) === $featureBaseline, 'Replacement rollback not exact');
    $undo = $app->site->requestRollback($draft['id']); $approve($undo['requestId']);
    expect(snapshot($root) === $baseline, 'WebP acceptance rollback failed');
    echo "PASS Part 4 WebP featured-image acceptance, private assets, replace/remove and rollback\n";

    // Metadata still updates all relevant paginated/category/tag/author entries
    // on the large export, without pulling unrelated archives into the request.
    $largeEdit = $app->site->editArticle($path);
    $largeEdit = $app->site->updatePreview($largeEdit['id'], metadata: ['title' => 'Part 4 on a large site', 'description' => 'Updated large-site summary']);
    $largeRequest = $app->site->requestPublication($largeEdit['id'], $largeEdit['revision']);
    $approve($largeRequest['requestId']);
    foreach (['page/2/index.html', 'build-diary/index.html', 'author/larsborg/index.html', 'tag/staticmate/index.html'] as $file) {
        $source = file_get_contents("$root/$file");
        expect(substr_count($source, $url) === 1 && str_contains($source, 'Part 4 on a large site')
            && str_contains($source, 'Updated large-site summary'), 'Large-site metadata edit omitted/duplicated a relevant archive entry');
    }
    $afterLargeEdit = snapshot($root);
    foreach ($baseline as $file => $bytes) {
        if (!in_array($file, $largeRequest['paths'], true)) {
            expect($afterLargeEdit[$file] === $bytes, 'Large-site metadata edit changed an unrelated file');
        }
    }
    $undo = $app->site->requestRollback($largeEdit['id']); $approve($undo['requestId']);
    expect(snapshot($root) === $baseline, 'Large-site metadata rollback was not exact');

    // Existing thumbnail conventions are still updated for a featured-only edit.
    $thumbFile = 'build-diary/index.html';
    writeFixture($root, $thumbFile, str_replace('<a href="' . $url . '">',
        '<a href="' . $url . '"><img src="/wp-content/uploads/2020/01/existing-image.webp" alt="Existing thumbnail">', $baseline[$thumbFile]));
    $thumbBaseline = snapshot($root);
    $thumbEdit = $app->site->editArticle($path);
    $thumbImage = $tool('upload_image', ['id' => $thumbEdit['id'], 'base64' => base64_encode($webp)]);
    $thumbEdit = $app->site->updatePreview($thumbEdit['id'], featuredImage: ['imageId' => $thumbImage['imageId'], 'alt' => 'Updated thumbnail']);
    $thumbRequest = $app->site->requestPublication($thumbEdit['id'], $thumbEdit['revision'], [$thumbImage['imageId']]);
    expect(in_array($thumbFile, $thumbRequest['paths'], true), 'Featured-only request omitted an existing listing thumbnail');
    $approve($thumbRequest['requestId']);
    expect(ArticleEditing::value(file_get_contents("$root/$thumbFile"), '//img/@src') === '/' . $thumbImage['path'], 'Listing thumbnail was not updated');
    expect(file_get_contents("$root/wp-content/uploads/2020/01/existing-image.webp") === $webp, 'Existing public media was removed');
    $undo = $app->site->requestRollback($thumbEdit['id']); $approve($undo['requestId']);
    expect(snapshot($root) === $thumbBaseline, 'Thumbnail update rollback was not exact');
    writeFixture($root, $thumbFile, $baseline[$thumbFile]);

    // Retain the existing bound for a genuinely oversized set of affected bases.
    $tooWide = $app->site->editArticle($path);
    $tags = array_map(static fn ($n) => 'tag-unrelated-' . $n, range(1, 201));
    $tooWide = $app->site->updatePreview($tooWide['id'], patches: [['find' => 'category-build-diary tag-staticmate',
        'replace' => 'category-build-diary tag-staticmate ' . implode(' ', $tags)]]);
    refuse(fn () => $app->site->requestPublication($tooWide['id'], $tooWide['revision']), 'OSJ archive discovery exceeds its safety limit.');
    expect(snapshot($root) === $baseline, 'Oversized affected-archive request changed public files');
    echo "PASS large-site scoped discovery, existing thumbnails, metadata propagation, preserved safety bound and rollback\n";

    // Inline images and an older article absent from RSS.
    $oldFeed = '<rss version="2.0"><channel><item><title>Newer only</title></item></channel></rss>';
    writeFixture($root, 'feed/index.xml', $oldFeed);
    $olderBaseline = snapshot($root);
    $draft = $app->site->editArticle($path);
    $upload = $tool('upload_image', ['id' => $draft['id'], 'base64' => base64_encode($webp)]);
    $inline = $app->site->updatePreview($draft['id'], patches: [['find' => '<h2 id="old">Old heading</h2>',
        'replace' => '<h2 id="old">Revised heading</h2><img src="/' . $upload['path'] . '" alt="Inline">']]);
    $req = $app->site->requestPublication($draft['id'], $inline['revision'], [$upload['imageId']]); $approve($req['requestId']);
    expect(file_get_contents("$root/feed/index.xml") === $oldFeed, 'Old article reinserted into RSS');
    $undo = $app->site->requestRollback($draft['id']); $approve($undo['requestId']);
    expect(snapshot($root) === $olderBaseline, 'Inline image rollback failed');

    $a = $app->site->editArticle($path); $b = $app->site->editArticle($path);
    $a = $app->site->updatePreview($a['id'], patches: [['find' => 'small typo', 'replace' => 'first edit']]);
    $b = $app->site->updatePreview($b['id'], patches: [['find' => 'small typo', 'replace' => 'second edit']]);
    $reqA = $app->site->requestPublication($a['id'], $a['revision']);
    $reqB = $app->site->requestPublication($b['id'], $b['revision']);
    $approve($reqA['requestId']);
    refuse(fn () => $app->site->requestPublication($b['id'], $b['revision']), 'changed');
    refuse(fn () => $app->site->executeRequest($reqB['requestId']), 'stale');
    expect($app->site->requestStatus($reqB['requestId'])['status'] === 'stale', 'Stale approval status missing');
    $undo = $app->site->requestRollback($a['id']); $approve($undo['requestId']);
    expect(snapshot($root) === $olderBaseline, 'Concurrent test rollback failed');

    $draft = $app->site->editArticle($path);
    $failureImage = $tool('upload_image', ['id' => $draft['id'], 'base64' => base64_encode($webp)]);
    $draft = $app->site->updatePreview($draft['id'], patches: [['find' => 'small typo', 'replace' => 'failure edit']],
        metadata: ['description' => 'Failure summary'], featuredImage: ['imageId' => $failureImage['imageId'], 'alt' => 'Failure fixture']);
    $req = $app->site->requestPublication($draft['id'], $draft['revision'], [$failureImage['imageId']]);
    $GLOBALS['editArticleFile'] = "$root/$path";
    $GLOBALS['editFailDestination'] = str_replace('\\', '/', "$root/build-diary/index.html");
    refuse(fn () => $app->site->executeRequest($req['requestId']), 'restored');
    expect(str_contains($GLOBALS['editSawArticle'], 'failure edit'), 'Failure did not occur after article overwrite');
    expect(snapshot($root) === $olderBaseline, 'Partial edit failure did not restore files');
    echo "PASS inline images, older RSS exclusion, concurrent edits, stale final approval and partial failure recovery\n";

    // Deliberate category/tag changes update both old and new archives, retaining URL/date.
    $newArchive = str_replace($card, '', $listing);
    foreach (['notes-opinions/index.html', 'tag/tooling/index.html'] as $file) { writeFixture($root, $file, $newArchive); }
    $app->site->configureSite(articleDirectory: '', editableFiles: [...$editable, 'notes-opinions/index.html', 'tag/tooling/index.html'], imagesDirectory: 'assets/images');
    $taxBaseline = snapshot($root);
    $tax = $app->site->editArticle($path);
    $tax = $app->site->updatePreview($tax['id'], patches: [['find' => 'category-build-diary tag-staticmate', 'replace' => 'category-notes-opinions tag-tooling']]);
    $req = $app->site->requestPublication($tax['id'], $tax['revision']); $approve($req['requestId']);
    foreach (['build-diary/index.html', 'tag/staticmate/index.html'] as $file) { expect(!str_contains(file_get_contents("$root/$file"), $url), 'Old taxonomy archive retained article'); }
    foreach (['notes-opinions/index.html', 'tag/tooling/index.html'] as $file) {
        $source = file_get_contents("$root/$file");
        expect(substr_count($source, $url) === 1 && strpos($source, 'Newer article') < strpos($source, '>Part 4<'), 'New taxonomy archive duplicate/reorder');
    }
    $undo = $app->site->requestRollback($tax['id']); $approve($undo['requestId']);
    expect(snapshot($root) === $taxBaseline, 'Taxonomy rollback was not exact');
    echo "PASS deliberate category/tag membership changes, chronological archives and exact rollback\n";

    // Moving an older article shrinks one archive and grows another using existing pagers.
    $ten = '';
    for ($i = 1; $i <= 10; ++$i) { $ten .= str_replace(['/build-diary/newer/', 'Newer article'], ['/build-diary/newer-' . $i . '/', 'Newer article ' . $i], $newer); }
    $paged = '<!doctype html><html><head><title>Archive &#8211; Old Stack Journal</title></head><body class="archive"><div class="timeline-list">%s</div><nav class="navigation pagination"><div class="nav-links"><span class="page-numbers current">1</span></div></nav></body></html>';
    writeFixture($root, 'build-diary/index.html', sprintf($paged, $ten));
    writeFixture($root, 'build-diary/page/2/index.html', sprintf($paged, $card));
    writeFixture($root, 'notes-opinions/index.html', sprintf($paged, $ten));
    $app->site->configureSite(articleDirectory: '', editableFiles: [...$editable, 'notes-opinions/index.html', 'tag/tooling/index.html', 'build-diary/page/2/index.html'], imagesDirectory: 'assets/images');
    $paginationBaseline = snapshot($root);
    $tax = $app->site->editArticle($path);
    $tax = $app->site->updatePreview($tax['id'], patches: [['find' => 'category-build-diary tag-staticmate', 'replace' => 'category-notes-opinions tag-tooling']]);
    $req = $app->site->requestPublication($tax['id'], $tax['revision']);
    expect(in_array('notes-opinions/page/2/index.html', $req['paths'], true) && in_array('build-diary/page/2/index.html', $req['paths'], true), 'Pagination changes not frozen');
    $approve($req['requestId']);
    expect(!is_file("$root/build-diary/page/2/index.html") && substr_count(file_get_contents("$root/notes-opinions/page/2/index.html"), $url) === 1, 'Pagination move duplicated/lost article');
    $undo = $app->site->requestRollback($tax['id']); $approve($undo['requestId']);
    expect(snapshot($root) === $paginationBaseline, 'Pagination creation/deletion rollback not exact');
    echo "PASS taxonomy archive pagination creation/deletion, chronological placement and rollback\n";

    // Explicit HTML mode preserves layout and rejects mixed/identity-changing inputs.
    $draft = $app->site->editArticle($path);
    $fullEdit = $tool('update_preview', ['id' => $draft['id'], 'html' => str_replace('small typo', 'full HTML correction', $original)]);
    expect(str_contains($fullEdit['content'], 'full HTML correction'), 'Standalone HTML editing failed');
    expect($rpc('update_preview', ['id' => $draft['id'], 'html' => $original, 'title' => 'Mixed'])['isError'] ?? false, 'Mixed HTML/title mode accepted');
    refuse(fn () => $app->site->updatePreview($draft['id'], html: str_replace('post-412', 'post-999', $original)), 'preserve');
    file_put_contents("$root/$path", str_replace('small typo', 'External newer correction', $original));
    refuse(fn () => $app->site->requestPublication($draft['id'], $fullEdit['revision']), 'changed');
    file_put_contents("$root/$path", $original);
    $pending = $app->site->requestPublication($draft['id'], $fullEdit['revision']);
    $app->site->updatePreview($draft['id'], patches: [['find' => 'full HTML correction', 'replace' => 'Newer draft revision']]);
    refuse(fn () => $app->site->executeRequest($pending['requestId']), 'stale');
    $draft = $app->site->editArticle($path);
    $draft = $app->site->updatePreview($draft['id'], patches: [['find' => 'small typo', 'replace' => 'Protected rollback edit']]);
    $req = $app->site->requestPublication($draft['id'], $draft['revision']); $approve($req['requestId']);
    $approvedHtml = file_get_contents("$root/$path");
    file_put_contents("$root/$path", str_replace('Protected rollback edit', 'Later independent edit', $approvedHtml));
    refuse(fn () => $app->site->requestRollback($draft['id']), 'unsafe');
    file_put_contents("$root/$path", $approvedHtml);
    $undo = $app->site->requestRollback($draft['id']); $approve($undo['requestId']);
    echo "PASS full HTML mode, mixed-input rejection, external changes and unsafe rollback rejection\n";

} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
    rmdir($tmp);
}
}
