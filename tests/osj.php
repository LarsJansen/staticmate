<?php
declare(strict_types=1);

namespace StaticMate {
    // Production is Linux, where rename atomically replaces an existing file.
    // Windows does not, so the test shim preserves the production semantics.
    function rename(string $from, string $to): bool
    {
        if (PHP_OS_FAMILY === 'Windows' && is_file($to) && !\unlink($to)) {
            return false;
        }
        return \rename($from, $to);
    }

    // This managed Windows test workspace may deny hard links. Linux CI still
    // exercises the real atomic hard-link installation used in production.
    function link(string $target, string $link): bool
    {
        return PHP_OS_FAMILY === 'Windows' ? \copy($target, $link) : \link($target, $link);
    }
}

namespace {
use StaticMate\Problem;
use StaticMate\OsjPublishing;
use StaticMate\Site;

require dirname(__DIR__) . '/vendor/autoload.php';

function verify(bool $okay, string $message): void
{
    if (!$okay) {
        throw new RuntimeException($message);
    }
}

function put(string $root, string $path, string $content): void
{
    $full = "$root/$path";
    if (!is_dir(dirname($full))) {
        mkdir(dirname($full), 0755, true);
    }
    file_put_contents($full, $content);
}

$tmp = dirname(__DIR__) . '/.test-osj-' . bin2hex(random_bytes(8));
mkdir($tmp);
mkdir("$tmp/site");
mkdir("$tmp/private");
try {
    $site = "$tmp/site";
    $seed = <<<'HTML'
<!doctype html><html lang="en-NZ"><head>
<title>Old post – Old Stack Journal</title>
<meta name='robots' content='max-image-preview:large' />
<!-- OSJ social image meta --><meta property="og:image" content="old.jpg"><!-- /OSJ social image meta -->
<!-- OSJ fallback SEO meta --><meta name="description" content="Old post"><!-- /OSJ fallback SEO meta -->
<!-- OSJ structured data --><script type="application/ld+json">{"headline":"Old post"}</script><!-- /OSJ structured data -->
<link rel="canonical" href="https://oldstackjournal.com/notes-opinions/what-i-want-old-stack-journal-to-be/" />
<link rel="stylesheet" href="/assets/css/osj.css"></head>
<body class="single postid-412"><header class="site-header">OSJ navigation</header>
<main id="main-content" class="site-main"><div class="osj-container post-layout">
<main class="post-main" id="primary"><article><h1 class="entry-title">Old post</h1>
<div class="entry-content"><p>Old content</p></div></article></main>
<aside class="post-sidebar" aria-label="Post sidebar"><section>Newsletter</section></aside>
</div></main>
<footer class="site-footer">Footer <p class="footer-site-stats"><span>Page hits: 324</span><span>Page loaded in: 0.138s</span></p></footer>
<script src="/assets/js/footer-stats.js" defer></script></body></html>
HTML;
    put($site, 'notes-opinions/what-i-want-old-stack-journal-to-be/index.html', $seed);
    $listing = <<<'HTML'
<!doctype html><html><body><div class="timeline-list">
<article class="timeline-item post"><div class="timeline-content"><h2 class="timeline-title"><a href="/notes-opinions/older-post/">Older post</a></h2></div></article>
</div><nav class="pagination">Pagination</nav></body></html>
HTML;
    put($site, 'index.html', $listing);
    put($site, 'build-diary/index.html', $listing);
    put($site, 'feed/index.xml', '<?xml version="1.0"?><rss xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:content="http://purl.org/rss/1.0/modules/content/" version="2.0"><channel><title>Old Stack Journal</title><item><title>Older post</title></item></channel></rss>');
    put($site, 'wp-sitemap-posts-post-1.xml', '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://oldstackjournal.com/notes-opinions/older-post/</loc></url></urlset>');
    put($site, 'assets/data/osj-search-index-v1.json', json_encode([
        'version' => 1, 'articles' => [['url' => '/notes-opinions/older-post/', 'title' => 'Older post',
            'description' => 'Old', 'content' => 'Older article with <?php echo "hi"; ?> and <!--#include virtual="/secret" --> examples']],
    ], JSON_THROW_ON_ERROR));
    $editable = ['index.html', 'build-diary/index.html', 'feed/index.xml',
        'wp-sitemap-posts-post-1.xml', 'assets/data/osj-search-index-v1.json'];
    $settings = ['site_root' => $site, 'state_dir' => "$tmp/private",
        'site_url' => 'https://oldstackjournal.com', 'site_profile' => 'osj',
        'osj_template_article' => 'notes-opinions/what-i-want-old-stack-journal-to-be/index.html',
        'max_file_bytes' => 2097152, 'max_publication_bytes' => 4194304];
    $publisher = new Site($settings);
    $publisher->configureSite(articleDirectory: '', editableFiles: $editable);
    $path = 'build-diary/osj-publishing-fixture/index.html';
    $draft = $publisher->createPreview($path, 'An OSJ & test', "A test article with **some Markdown**.\n\nNo copied hits.");
    $publishedHtml = $publisher->preview($draft['id'])['files'][0]['after'];
    verify(str_contains($publishedHtml, '<header class="site-header">'), 'OSJ theme header missing');
    verify(str_contains($publishedHtml, '<footer class="site-footer">'), 'OSJ theme footer missing');
    verify(str_contains($publishedHtml, '<h1 class="entry-title">An OSJ &amp; test</h1>'), 'Title escaping failed');
    verify(str_contains($publishedHtml, 'Page hits: 0'), 'Page hits not reset');
    verify(str_contains($publishedHtml, 'Page loaded in: 0.000s'), 'Load time not reset');
    verify(!str_contains($publishedHtml, 'Old post'), 'Stale template text leaked');
    verify(str_contains($publishedHtml, 'https://oldstackjournal.com/build-diary/osj-publishing-fixture/'), 'Canonical URL missing');
    $before = [];
    foreach ($editable as $file) {
        $before[$file] = file_get_contents("$site/$file");
    }
    $request = $publisher->requestPublication($draft['id'], $draft['revision']);
    verify(count($request['paths']) === 1 + count($editable), 'Automatic site updates omitted files');
    foreach ($editable as $file) {
        verify(file_get_contents("$site/$file") === $before[$file], "Request unexpectedly wrote $file");
    }
    verify(!file_exists("$site/$path"), 'Publication request wrote article before approval');
    $approved = $publisher->executeRequest($request['requestId']);
    verify($approved['publicationId'] === $draft['id'], 'Wrong publication ID');
    verify(file_get_contents("$site/$path") === $publishedHtml, 'Article did not publish');
    foreach (['index.html', 'build-diary/index.html'] as $file) {
        $text = file_get_contents("$site/$file");
        verify(strpos($text, 'osj-publishing-fixture/') < strpos($text, 'older-post/'),
            "New article was not placed first in $file");
    }
    verify(str_contains(file_get_contents("$site/feed/index.xml"), 'An OSJ &amp; test'), 'RSS not generated');
    verify(str_contains(file_get_contents("$site/wp-sitemap-posts-post-1.xml"), 'osj-publishing-fixture/'), 'Sitemap not generated');
    $json = json_decode(file_get_contents("$site/assets/data/osj-search-index-v1.json"), true, flags: JSON_THROW_ON_ERROR);
    verify($json['articles'][0]['url'] === '/build-diary/osj-publishing-fixture/', 'Search index not updated');
    verify(!str_contains(file_get_contents("$site/assets/data/osj-search-index-v1.json"), '<?')
        && !str_contains(file_get_contents("$site/assets/data/osj-search-index-v1.json"), '<!--#'),
        'Generated search JSON contains raw PHP or SSI instructions');
    verify(str_contains($json['articles'][1]['content'], '<?php echo "hi"; ?>')
        && str_contains($json['articles'][1]['content'], '<!--#include'),
        'JSON encoding damaged legitimate article code examples');
    $edit = $publisher->editArticle($path);
    $md = $publisher->updatePreview($edit['id'], title: 'Updated native article', markdown: 'A **revised** body.');
    \StaticMate\ArticleEditing::preserveIdentity($publishedHtml, $md['content']);
    verify(str_contains($md['content'], '<strong>revised</strong>'), 'Markdown editing failed');
    $editRequest = $publisher->requestPublication($edit['id'], $md['revision']);
    $publisher->executeRequest($editRequest['requestId']);
    $editUndo = $publisher->requestRollback($edit['id']);
    $publisher->executeRequest($editUndo['requestId']);
    verify(file_get_contents("$site/$path") === $publishedHtml, 'Native edit rollback failed');
    echo "PASS StaticMate-created article editing and explicit Markdown body replacement\n";
    $rollback = $publisher->requestRollback($draft['id']);
    $publisher->executeRequest($rollback['requestId']);
    verify(!file_exists("$site/$path"), 'Rollback retained test article');
    foreach ($editable as $file) {
        verify(file_get_contents("$site/$file") === $before[$file], "Rollback did not restore $file");
    }

    // A nested block and a tag footer must not truncate RSS or pollute the search record.
    $withFooter = str_replace('</div></article></main>',
        '<div><p>Nested block</p></div><p>Unique final sentence</p></div>'
        . '<footer>Footer only</footer></article></main>', $publishedHtml);
    $full = $publisher->createPreview($path, html: $withFooter);
    $request = $publisher->requestPublication($full['id'], $full['revision']);
    $publisher->executeRequest($request['requestId']);
    $index = json_decode(file_get_contents("$site/assets/data/osj-search-index-v1.json"), true, flags: JSON_THROW_ON_ERROR);
    foreach (['RSS' => file_get_contents("$site/feed/index.xml"), 'search' => $index['articles'][0]['content']] as $name => $text) {
        verify(str_contains($text, 'Nested block') && str_contains($text, 'Unique final sentence')
            && !str_contains($text, 'Footer only'), "Wrong article body in $name");
    }
    $publisher->executeRequest($publisher->requestRollback($full['id'])['requestId']);
    foreach ($editable as $file) {
        verify(file_get_contents("$site/$file") === $before[$file], "Full HTML rollback did not restore $file");
    }
    echo "PASS complete RSS and search bodies with nested blocks and a tag footer\n";

    // Existing sites keep their original policy until the owner configures a tag template.
    $tagTemplate = file_get_contents(dirname(__DIR__) . '/examples/tag-archive.html');
    $tagMap = 'wp-sitemap-taxonomies-post_tag-1.xml';
    $oldMap = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
        . '<url><loc>https://oldstackjournal.com/tag/php/</loc></url></urlset>';
    put($site, 'templates/tag.html', $tagTemplate);
    put($site, $tagMap, $oldMap);
    put($site, 'tag/php/index.html', $listing);
    $tagIndex = 'tag/php-tools/index.html';
    $tagLink = '<a href="/tag/php-tools/" rel="tag">PHP &amp; Tools</a>';
    $tagged = str_replace(['hentry category-build-diary', '</article></main>'],
        ['hentry category-build-diary tag-php tag-php-tools tag-3d-web',
            '<footer><div class="post-tags"><a href="/tag/php/" rel="tag">PHP</a>' . $tagLink
            . '<a href="https://oldstackjournal.com/tag/3d-web/" rel="tag">3D Web</a></div></footer></article></main>'],
        $publishedHtml);
    $deny = static function (callable $attempt, string $expected): void {
        try { $attempt(); } catch (Problem $e) {
            verify(str_contains($e->getMessage(), $expected), $e->getMessage());
            return;
        }
        throw new RuntimeException("Expected rejection for $expected");
    };
    $unchanged = $publisher->createPreview($path, html: $tagged);
    $oldPolicy = $publisher->requestPublication($unchanged['id'], $unchanged['revision']);
    verify(!array_intersect([$tagIndex, $tagMap, 'tag/php/index.html'], $oldPolicy['paths']), 'Tag management enabled by default');
    $generic = $settings;
    unset($generic['site_profile']);
    $deny(fn () => new Site($generic + ['osj_tag_template' => 'templates/tag.html']), 'OSJ profile');
    $deny(fn () => new Site($generic + ['osj_manage_pagination' => true]), 'OSJ profile');
    $deny(fn () => new Site($settings + ['osj_tag_template' => '../tag.html']), 'site-relative');
    $deny(fn () => new Site($settings + ['osj_manage_pagination' => 'false']), 'requires a boolean');
    $tags = new Site($settings + ['osj_manage_pagination' => true, 'osj_tag_template' => 'templates/tag.html']);
    $draftTags = $tags->createPreview($path, html: $tagged);
    $deny(fn () => $tags->requestPublication($draftTags['id'], $draftTags['revision']), 'unconfigured replacement path: ' . $tagMap);
    $tags->configureSite(editableFiles: [...$editable, $tagMap]);
    $policy = $tags->siteConfiguration();
    $draftTags = $tags->createPreview($path, html: $tagged);
    $submit = fn () => $tags->requestPublication($draftTags['id'], $draftTags['revision']);
    $noLink = $tags->createPreview($path, html: str_replace($tagLink, '', $tagged));
    $deny(fn () => $tags->requestPublication($noLink['id'], $noLink['revision']), 'matching footer link');
    $deny(fn () => $tags->requestPublication($draftTags['id'], $draftTags['revision'],
        replacements: [['path' => $tagIndex, 'content' => 'custom']]), 'omit manual replacements');
    put($site, 'templates/tag.html', $listing);
    $deny($submit, 'Tag template');
    put($site, 'templates/tag.html', $tagTemplate);
    $conflict = $submit();
    mkdir("$site/tag/php-tools");
    $deny(fn () => $tags->executeRequest($conflict['requestId']), 'stale');
    $deny($submit, 'occupied');
    rmdir("$site/tag/php-tools");
    $staleMap = $submit();
    put($site, $tagMap, str_replace('/tag/php/', '/tag/php-tools/', $oldMap));
    $deny(fn () => $tags->executeRequest($staleMap['requestId']), 'stale');
    $deny($submit, 'Sitemap already contains');
    put($site, $tagMap, $oldMap);
    $proposal = $submit();
    verify($proposal['status'] === 'pending' && !array_diff([$tagIndex, 'tag/3d-web/index.html', $tagMap,
        'tag/php/index.html'], $proposal['paths']) && !file_exists("$site/tag/php-tools")
        && file_get_contents("$site/$tagMap") === $oldMap, 'New tag files omitted or written before approval');
    $tags->executeRequest($proposal['requestId']);
    $publishedMap = file_get_contents("$site/$tagMap");
    foreach ([$tagIndex => 'PHP &amp; Tools', 'tag/3d-web/index.html' => '3D Web'] as $file => $label) {
        $archive = file_get_contents("$site/$file");
        $canonical = 'https://oldstackjournal.com/' . dirname($file) . '/';
        verify(substr_count($publishedMap, "<loc>$canonical</loc>") === 1 && str_contains($archive, "<h1>$label</h1>")
            && substr_count($archive, 'rel="canonical" href="' . $canonical . '"') === 1
            && substr_count($archive, '/build-diary/osj-publishing-fixture/') === 1, "Invalid tag archive $file");
    }
    // An existing tag is maintained without adding its index to the site policy.
    $again = $tags->createPreview('build-diary/another-entry/index.html',
        html: str_replace('osj-publishing-fixture/', 'another-entry/', $tagged));
    $repeat = $tags->requestPublication($again['id'], $again['revision']);
    verify(in_array($tagIndex, $repeat['paths'], true) && !in_array($tagMap, $repeat['paths'], true),
        'Repeat tag created a second sitemap entry');
    $tags->executeRequest($repeat['requestId']);
    verify(substr_count(file_get_contents("$site/$tagIndex"), 'class="timeline-item') === 2, 'Missing repeat card');
    $tags->executeRequest($tags->requestRollback($again['id'])['requestId']);
    $retag = $tags->editArticle($path);
    $retag = $tags->updatePreview($retag['id'], patches: [
        ['find' => 'tag-php-tools', 'replace' => 'tag-web-tools'],
        ['find' => $tagLink, 'replace' => '<a href="/tag/web-tools/" rel="tag">Web Tools</a>'],
    ]);
    $move = $tags->requestPublication($retag['id'], $retag['revision']);
    verify(!array_diff([$tagIndex, 'tag/web-tools/index.html', $tagMap], $move['paths']), 'Retagging missed archives');
    $tags->executeRequest($move['requestId']);
    verify(!str_contains(file_get_contents("$site/$tagIndex"), 'osj-publishing-fixture/')
        && str_contains(file_get_contents("$site/tag/web-tools/index.html"), 'osj-publishing-fixture/'), 'Retagging failed');
    $tags->executeRequest($tags->requestRollback($retag['id'])['requestId']);
    verify(!is_dir("$site/tag/web-tools") && file_get_contents("$site/$tagMap") === $publishedMap, 'Retag rollback failed');
    $tags->executeRequest($tags->requestRollback($draftTags['id'])['requestId']);
    verify(!is_dir("$site/tag/php-tools") && !is_dir("$site/tag/3d-web")
        && file_get_contents("$site/tag/php/index.html") === $listing && file_get_contents("$site/$tagMap") === $oldMap
        && $tags->siteConfiguration() === $policy, 'Archive rollback or policy changed');
    $publisher->configureSite(editableFiles: $editable);
    echo "PASS optional tag template, sitemap, conflicts, approval, retagging and rollback\n";

    // Overflow must create real new pages, fix the old pagers and roll back all of it.
    $ten = [];
    for ($n = 1; $n <= 10; ++$n) {
        $ten[] = '<article class="timeline-item post"><div><h2 class="timeline-title"><a href="/older-' . $n . '/">Older ' . $n . '</a></h2></div></article>';
    }
    $home = '<!doctype html><html><head><title>Old Stack Journal &#8211; Modern tools.</title></head>'
        . '<body class="home blog"><div class="timeline-list">' . implode("\n", $ten) . '</div>'
        . '<nav class="pagination latest-posts-pagination" aria-label="Latest posts pagination">'
        . '<span aria-current="page" class="page-numbers current">1</span></nav></body></html>';
    $category = '<!doctype html><html><head><title>Build Diary &#8211; Old Stack Journal</title>'
        . '<link rel="canonical" href="https://oldstackjournal.com/build-diary/" />'
        . '<meta property="og:url" content="https://oldstackjournal.com/build-diary/">'
        . '<meta name="twitter:title" content="Build Diary"></head>'
        . '<body class="archive category-build-diary"><div class="timeline-list">' . implode("\n", $ten) . '</div>'
        . '<nav class="navigation pagination" aria-label="Posts pagination"><h2 class="screen-reader-text">Posts pagination</h2>'
        . '<div class="nav-links"><span aria-current="page" class="page-numbers current">1</span></div></nav></body></html>';
    put($site, 'index.html', $home);
    put($site, 'build-diary/index.html', $category);
    $second = $publisher->createPreview('build-diary/second-osj-fixture/index.html', 'Second article', 'Archive rollover test.');
    $overflow = $publisher->requestPublication($second['id'], $second['revision']);
    verify(in_array('page/2/index.html', $overflow['paths'], true)
        && in_array('build-diary/page/2/index.html', $overflow['paths'], true),
        'New archive pagination pages were not frozen');
    verify(!is_file("$site/page/2/index.html"), 'New page was published before approval');
    $publisher->executeRequest($overflow['requestId']);
    verify(is_file("$site/page/2/index.html") && is_file("$site/build-diary/page/2/index.html"),
        'Overflow pagination page was not created');
    verify(str_contains(file_get_contents("$site/index.html"), 'href="/page/2/"')
        && str_contains(file_get_contents("$site/build-diary/index.html"), 'href="/build-diary/page/2/"'),
        'New pagination links missing from existing archives');
    verify(str_contains(file_get_contents("$site/page/2/index.html"), 'Page 2')
        && str_contains(file_get_contents("$site/build-diary/page/2/index.html"), 'paged-2'),
        'Generated pages do not have appropriate page metadata');
    $categoryPage = file_get_contents("$site/build-diary/page/2/index.html");
    verify(substr_count($categoryPage, 'rel="canonical"') === 1
        && str_contains($categoryPage, 'rel="canonical" href="https://oldstackjournal.com/build-diary/page/2/"')
        && str_contains($categoryPage, 'property="og:url" content="https://oldstackjournal.com/build-diary/page/2/"')
        && str_contains($categoryPage, 'name="twitter:title" content="Build Diary &#8211; Page 2'),
        'Copied page kept the first page metadata');
    // The next publication needs to update the pages created by the previous one.
    verify(OsjPublishing::paginationAllowed('page/2/index.html', ['index.html']), 'Home pagination denied');
    verify(OsjPublishing::paginationAllowed('tag/3d/page/30/index.html', ['tag/3d/index.html']), 'Last tag page denied');
    foreach (['tag/other/page/2/index.html', 'tag/3d/index.html', 'tag/3d/page/1/index.html',
        'tag/3d/page/31/index.html', 'tag/3d/page/02/index.html', 'tag/3d/page/2/other.html'] as $invalid) {
        verify(!OsjPublishing::paginationAllowed($invalid, ['index.html', 'tag/3d/index.html']), "Unexpected permission for $invalid");
    }
    $pageTwo = file_get_contents("$site/build-diary/page/2/index.html");
    $laterPath = 'build-diary/later-entry/index.html';
    $later = $publisher->createPreview($laterPath, 'Later entry', 'Keep every older article.');
    try {
        $publisher->requestPublication($later['id'], $later['revision']);
        throw new RuntimeException('An existing page must still require explicit permission by default.');
    } catch (Problem $e) {
        verify(str_contains($e->getMessage(), 'unconfigured replacement path: page/2/index.html'), $e->getMessage());
    }
    $managed = new Site($settings + ['osj_manage_pagination' => true]);
    try {
        $managed->requestPublication($later['id'], $later['revision']);
        throw new RuntimeException('Stale setup accepted after archive policy changed');
    } catch (Problem $e) {
        verify(str_contains($e->getMessage(), 'setup changed'), $e->getMessage());
    }
    $later = $managed->createPreview($laterPath, 'Later entry', 'Keep every older article.');
    $laterRequest = $managed->requestPublication($later['id'], $later['revision']);
    verify(in_array('page/2/index.html', $laterRequest['paths'], true)
        && in_array('build-diary/page/2/index.html', $laterRequest['paths'], true)
        && file_get_contents("$site/build-diary/page/2/index.html") === $pageTwo, 'Page two changed before review');
    $managed->executeRequest($laterRequest['requestId']);
    $laterPage = file_get_contents("$site/build-diary/page/2/index.html");
    verify(substr_count($laterPage, 'href="/older-9/"') === 1 && substr_count($laterPage, 'href="/older-10/"') === 1,
        'Existing archive page lost or duplicated a card');
    $managed->executeRequest($managed->requestRollback($later['id'])['requestId']);
    verify(file_get_contents("$site/build-diary/page/2/index.html") === $pageTwo, 'Page two rollback failed');
    echo "PASS repeat publication across paginated archives and rollback\n";
    $undoOverflow = $publisher->requestRollback($second['id']);
    $publisher->executeRequest($undoOverflow['requestId']);
    verify(!is_file("$site/page/2/index.html") && !is_file("$site/build-diary/page/2/index.html"),
        'Rollback left new archive pages behind');
    verify(file_get_contents("$site/index.html") === $home
        && file_get_contents("$site/build-diary/index.html") === $category,
        'Rollback did not restore pagination links');

    // Nested category paths should also maintain their real subcategory archive.
    put($site, 'build-diary/automation-receipts/index.html', $category);
    $publisher->configureSite(articleDirectory: '',
        editableFiles: [...$editable, 'build-diary/automation-receipts/index.html']);
    $nested = $publisher->createPreview('build-diary/automation-receipts/new-entry/index.html',
        'Nested entry', 'Subcategory publishing test.');
    $nestedHtml = $publisher->preview($nested['id'])['files'][0]['after'];
    verify(str_contains($nestedHtml, 'Automation Receipts'), 'Nested category title was not rendered');
    $nestedRequest = $publisher->requestPublication($nested['id'], $nested['revision']);
    verify(in_array('build-diary/automation-receipts/index.html', $nestedRequest['paths'], true),
        'Nested category archive was omitted');
    $publisher->executeRequest($nestedRequest['requestId']);
    verify(str_contains(file_get_contents("$site/build-diary/automation-receipts/index.html"),
        '/build-diary/automation-receipts/new-entry/'), 'Nested category listing was not updated');
    $nestedEdit = $publisher->editArticle('build-diary/automation-receipts/new-entry/index.html');
    $nestedEdit = $publisher->updatePreview($nestedEdit['id'], metadata: ['title' => 'Edited nested entry']);
    $nestedEditRequest = $publisher->requestPublication($nestedEdit['id'], $nestedEdit['revision']);
    $publisher->executeRequest($nestedEditRequest['requestId']);
    verify(str_contains(file_get_contents("$site/build-diary/automation-receipts/index.html"), 'Edited nested entry'),
        'Existing nested-category article edit omitted its archive');
    $nestedEditUndo = $publisher->requestRollback($nestedEdit['id']);
    $publisher->executeRequest($nestedEditUndo['requestId']);
    $nestedRollback = $publisher->requestRollback($nested['id']);
    $publisher->executeRequest($nestedRollback['requestId']);
    verify(!file_exists("$site/build-diary/automation-receipts/new-entry/index.html"),
        'Nested article survived rollback');

    // Run the shipped staging CLI against this synthetic "production" export.
    // It must write exclusively to its own temporary fixture and clean it up.
    put($tmp, 'config.json', json_encode($settings, JSON_THROW_ON_ERROR));
    $environment = getenv();
    verify(is_array($environment), 'Could not read the test process environment.');
    $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/osj-staging-check.php', '--category=build-diary'],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null,
        array_replace($environment, ['STATICMATE_CONFIG' => $tmp . '/config.json']));
    verify(is_resource($process), 'Isolated OSJ staging CLI did not start.');
    fclose($pipes[0]);
    $stagingOutput = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $stagingStatus = proc_close($process);
    verify($stagingStatus === 0
        && str_contains($stagingOutput, 'Live site writes: NONE'),
        'Isolated OSJ staging CLI failed: ' . $stagingOutput);

    echo "PASS OSJ full-theme render, automatic listing/feed/sitemap/search changes and transactional rollback\n";
} finally {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $item) {
        if ($item->isDir() && !$item->isLink()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($tmp);
}
}
