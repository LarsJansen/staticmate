<?php
declare(strict_types=1);

namespace StaticMate;

/**
 * Opt-in Old Stack Journal adapter. Reads the existing static export; never writes it.
 * The Site transaction still validates, freezes and independently approves every byte.
 */
final class OsjPublishing
{
    private const ARTICLE = '(//article[.//div[contains(concat(" ",normalize-space(@class)," ")," entry-content ")]])[1]';
    private const TAG_SITEMAP = 'wp-sitemap-taxonomies-post_tag-1.xml';
    private const PAGE = '~^((?:[a-z0-9][a-z0-9-]*/){0,3})page/(?:[2-9]|[12][0-9]|30)/index\.html$~D';
    private const CATEGORIES = [
        'ai-assisted-building' => 'AI-Assisted Building',
        'build-diary' => 'Build Diary',
        'how-tos-guides' => 'How-Tos & Guides',
        'notes-opinions' => 'Notes & Opinions',
        'simple-stack-web-dev' => 'Simple-Stack Web Dev',
        'vibe-coding' => 'Vibe Coding',
        'wordpress-plugins' => 'WordPress Plugins',
    ];

    public function __construct(
        private readonly string $root,
        private readonly string $siteUrl,
        private readonly string $templateArticle,
        private readonly string $timezone = 'Pacific/Auckland',
        private readonly ?string $tagTemplate = null,
    ) {
        if (!preg_match('~^https://[a-z0-9.-]+$~D', $siteUrl)
            || !in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            throw new Problem('Invalid OSJ site URL or time zone.');
        }
    }

    /** Limit derived access to numbered pages under an explicitly authorised listing. */
    public static function paginationAllowed(string $path, array $editableFiles): bool
    {
        return preg_match(self::PAGE, $path, $match) === 1
            && (in_array($match[1] . 'index.html', $editableFiles, true) || in_array($path, $editableFiles, true));
    }

    public function render(string $path, string $title, string $body): string
    {
        [$category, $url, $listingBase] = $this->article($path);
        $seed = $this->read($this->templateArticle);
        $mainStart = strpos($seed, '<main id="main-content" class="site-main">');
        $footerStart = strpos($seed, '<footer class="site-footer">');
        $sidebarStart = $footerStart === false ? false : strrpos(substr($seed, 0, $footerStart), '<aside class="post-sidebar"');
        $sidebarEnd = $sidebarStart === false ? false : strpos($seed, '</aside>', $sidebarStart);
        if ($mainStart === false || $footerStart === false || $sidebarStart === false || $sidebarEnd === false
            || $mainStart >= $sidebarStart || $sidebarEnd >= $footerStart) {
            throw new Problem('OSJ template article does not have the expected layout.');
        }
        $sidebar = substr($seed, $sidebarStart, $sidebarEnd + strlen('</aside>') - $sidebarStart);
        $when = new \DateTimeImmutable('now', new \DateTimeZone($this->timezone));
        $shortDate = $when->format('j F Y');
        $titleSafe = self::escape($title);
        $categorySafe = self::escape($this->categoryLabel($listingBase));
        $published = $when->format(DATE_ATOM);
        $canonical = $this->siteUrl . $url;
        $description = self::description($body);
        $image = null;
        if (preg_match('~<img\s[^>]*src=["\x27](/assets/images/[a-zA-Z0-9_.\/-]+)["\x27]~i', $body, $match)) {
            $image = $this->siteUrl . $match[1];
        }
        $content = '<main id="main-content" class="site-main">' . "\n"
            . '<div class="osj-container post-layout"><main class="post-main" id="primary">'
            . '<article class="post type-post status-publish format-standard hentry category-' . $category . '">'
            . '<header class="entry-header"><span class="category-label">' . $categorySafe . '</span>'
            . '<h1 class="entry-title">' . $titleSafe . '</h1><div class="entry-meta">'
            . '<span>By <a href="/author/larsborg/" rel="author">Lars Jansen</a></span>'
            . '<span> · </span><time datetime="' . $published . '">' . $shortDate . '</time>'
            . '</div></header><div class="entry-content">' . $body . '</div></article></main>'
            . $sidebar . '</div></main>' . "\n";
        $html = substr($seed, 0, $mainStart) . $content . substr($seed, $footerStart);
        $html = self::replaceOne($html, '~<title>.*?</title>~s',
            '<title>' . $titleSafe . ' &#8211; Old Stack Journal</title>');
        $html = self::replaceOne($html, '~<meta\s+name=["\x27]robots["\x27][^>]*>~i',
            '<meta name="robots" content="max-image-preview:large">');
        $html = self::replaceOne($html, '~<!-- OSJ social image meta -->.*?<!-- /OSJ social image meta -->~s', '');
        $html = self::replaceOne($html, '~<!-- OSJ fallback SEO meta -->.*?<!-- /OSJ fallback SEO meta -->~s', '');
        $html = self::replaceOne($html, '~<!-- OSJ structured data -->.*?<!-- /OSJ structured data -->~s', '');
        $headMeta = '<meta name="description" content="' . self::escape($description) . '">' . "\n"
            . '<meta property="og:type" content="article">' . "\n"
            . '<meta property="og:site_name" content="Old Stack Journal">' . "\n"
            . '<meta property="og:title" content="' . $titleSafe . '">' . "\n"
            . '<meta property="og:description" content="' . self::escape($description) . '">' . "\n"
            . '<meta property="og:url" content="' . self::escape($canonical) . '">' . "\n"
            . ($image !== null ? '<meta property="og:image" content="' . self::escape($image) . '">' . "\n" : '');
        $schema = [
            '@context' => 'https://schema.org', '@type' => 'BlogPosting',
            'headline' => $title, 'url' => $canonical, 'datePublished' => $published,
            'dateModified' => $published, 'description' => $description,
            'author' => ['@type' => 'Person', 'name' => 'Lars Jansen', 'url' => 'https://larsjansen.dev/'],
            'publisher' => ['@type' => 'Organization', 'name' => 'Old Stack Journal', 'url' => $this->siteUrl],
        ];
        if ($image !== null) {
            $schema['image'] = $image;
        }
        $headMeta .= '<script type="application/ld+json">'
            . json_encode($schema, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            . '</script>' . "\n";
        $html = self::replaceOne($html, '~<link rel="canonical" href="[^"]+" />~',
            '<link rel="canonical" href="' . self::escape($canonical) . '" />');
        $html = self::replaceOne($html, '~</head>~i', $headMeta . '</head>');
        $html = self::replaceOne($html, '~<body class="[^"]*">~',
            '<body class="wp-singular post-template-default single single-post single-format-standard wp-theme-osj">');
        $html = preg_replace('~Page hits:\s*[\d,]+~', 'Page hits: 0', $html) ?? $html;
        $html = preg_replace('~Page loaded in:\s*[\d.]+s~', 'Page loaded in: 0.000s', $html) ?? $html;
        if (str_contains($html, $this->templateArticle)) {
            throw new Problem('OSJ generated HTML retains a template-article reference.');
        }
        return $html;
    }

    public function validateArticlePath(string $path): void
    {
        $this->article($path);
    }

    public function siteOrigin(): string
    {
        return $this->siteUrl;
    }

    /** Replace existing entries in place: an edit never becomes a new publication. */
    public function planEdit(string $path, string $original, string $html, array $editableFiles): array
    {
        [, $url] = $this->article($path);
        $canonical = ArticleEditing::value($html, '//link[@rel="canonical"]/@href');
        if ($canonical !== $this->siteUrl . $url) {
            throw new Problem('OSJ canonical URL does not match the article path.');
        }
        $title = ArticleEditing::value($html, '//h1[contains(concat(" ",normalize-space(@class)," ")," entry-title ")]');
        $summary = ArticleEditing::value($html, '//meta[@name="description"]/@content');
        $body = ArticleEditing::content($html);
        $titleChanged = $title !== ArticleEditing::value($original, '//h1[contains(concat(" ",normalize-space(@class)," ")," entry-title ")]');
        $summaryChanged = $summary !== ArticleEditing::value($original, '//meta[@name="description"]/@content');
        $bodyChanged = $body !== ArticleEditing::content($original);
        if ($title === '' || $summary === '' || $body === '') {
            throw new Problem('OSJ edit needs its existing title, description and entry-content.');
        }
        $changes = [];
        $creations = [];
        $deletions = [];
        $oldMemberships = $this->memberships($original, $path, $editableFiles);
        $newMemberships = $this->memberships($html, $path, $editableFiles);
        $oldCategories = array_values(array_filter($oldMemberships, static fn ($base) => !str_starts_with($base, 'tag/')));
        $newCategories = array_values(array_filter($newMemberships, static fn ($base) => !str_starts_with($base, 'tag/')));
        $newCategory = $newCategories[0] ?? null;
        $categoryChanged = $oldCategories !== $newCategories;
        $archivePaths = array_unique([...$editableFiles, ...$this->editArchives($path, $original, $html, $oldMemberships, $newMemberships)]);
        $membershipChanges = array_unique([...array_diff($oldMemberships, $newMemberships), ...array_diff($newMemberships, $oldMemberships)]);
        $tagArchives = $this->managedTags([...$oldMemberships, ...$newMemberships]);
        $tagShells = $this->newTagShells($html, $tagArchives, $oldMemberships, $changes);
        foreach ($archivePaths as $listing) {
            if (!str_ends_with($listing, '.html')) { continue; }
            $before = $this->read($listing);
            $after = preg_replace_callback('~<article class="timeline-item\\b[\\s\\S]*?</article>~',
                function ($m) use ($url, $canonical, $title, $summary, $html, $titleChanged, $summaryChanged, $original, $categoryChanged, $newCategory) {
                    $xp = ArticleEditing::document($m[0]);
                    $matches = false;
                    foreach ($xp->query('//a/@href') as $href) {
                        if (in_array($href->nodeValue, [$url, $canonical], true)) { $matches = true; }
                    }
                    if (!$matches) { return $m[0]; }
                    $card = $m[0];
                    if ($titleChanged) {
                        $card = preg_replace_callback('~(<h[23]\\b[^>]*class=["\x27]timeline-title["\x27][^>]*>\\s*<a\\b[^>]*>).*?(</a>)~s',
                            static fn ($a) => $a[1] . self::escape($title) . $a[2], $card);
                    }
                    if ($summaryChanged) {
                        $card = preg_replace_callback('~(<p\\b[^>]*class=["\x27]timeline-excerpt["\x27][^>]*>).*?(</p>)~s',
                            static fn ($a) => $a[1] . self::escape($summary) . $a[2], $card);
                    }
                    if ($categoryChanged && $newCategory !== null) {
                        $card = preg_replace_callback('~<a\\b[^>]*class=["\x27]category-label["\x27][^>]*>.*?</a>~s',
                            fn () => '<a class="category-label" href="/' . self::escape($newCategory) . '/">' . self::escape($this->categoryLabel($newCategory)) . '</a>', $card);
                    }
                    // The current OSJ timeline has no thumbnails. Preserve layouts that
                    // do, replacing only their existing image element.
                    $featured = ArticleEditing::element($html, 'div', 'featured-image');
                    $oldFeatured = ArticleEditing::element($original, 'div', 'featured-image');
                    $oldBlock = $oldFeatured === null ? null : substr($original, $oldFeatured[0], $oldFeatured[1] - $oldFeatured[0]);
                    $newBlock = $featured === null ? null : substr($html, $featured[0], $featured[1] - $featured[0]);
                    if ($oldBlock === $newBlock) { return $card; }
                    if ($featured !== null && preg_match('~<img\\b[^>]*>~', substr($html, $featured[0], $featured[1] - $featured[0]), $img)) {
                        $card = preg_replace_callback('~<img\\b[^>]*>~', static fn () => $img[0], $card, 1);
                    } elseif ($featured === null) {
                        $card = preg_replace('~<img\\b[^>]*>~', '', $card);
                    }
                    return $card;
                }, $before);
            if ($after !== $before) { $changes[$listing] = $after; }
        }
        // Moving taxonomy membership redistributes the existing cards without
        // changing publication dates, URLs or archive templates.
        foreach ($membershipChanges as $base) {
            $paths = isset($tagShells[$base]) ? [$this->pagePath($base, 1)] : $this->listingPages($base);
            $cards = [];
            $pages = [];
            foreach ($paths as $file) {
                $source = $tagShells[$base] ?? $changes[$file] ?? $this->read($file);
                if (in_array($base, $tagArchives, true) && !isset($tagShells[$base])) {
                    $this->timelineCards($file, allowEmpty: $file === $this->pagePath($base, 1));
                }
                preg_match_all('~<article class="timeline-item\\b[\\s\\S]*?</article>~', $source, $matches);
                $pages[] = ['path' => $file, 'source' => $source, 'capacity' => max(1, count($matches[0]))];
                foreach ($matches[0] as $card) {
                    if (!$this->cardMatches($card, $url)) { $cards[] = $card; }
                }
            }
            if (in_array($base, $newMemberships, true)) {
                $date = ArticleEditing::value($html, '(//time)[1]/@datetime');
                $card = '<article class="timeline-item post"><div class="timeline-marker-wrap"><time class="timeline-date" datetime="' . self::escape($date) . '">'
                    . (new \DateTimeImmutable($date))->format('j M Y') . '</time><span class="timeline-dot" aria-hidden="true"></span></div><div class="timeline-content">'
                    . '<h2 class="timeline-title"><a href="' . self::escape($url) . '">' . self::escape($title) . '</a></h2><p class="timeline-excerpt">' . self::escape($summary) . '</p></div></article>';
                $position = count($cards);
                foreach ($cards as $i => $existingCard) {
                    $existingDate = ArticleEditing::value($existingCard, '//time/@datetime');
                    if ($existingDate === '') { throw new Problem('Taxonomy archive cards need dates for safe chronological insertion.'); }
                    if (new \DateTimeImmutable($existingDate) < new \DateTimeImmutable($date)) { $position = $i; break; }
                }
                array_splice($cards, $position, 0, [$card]);
            }
            $firstCapacity = max(10, $pages[0]['capacity']);
            $required = 1 + (int) ceil(max(0, count($cards) - $firstCapacity) / 10);
            if ($required > 30) { throw new Problem('OSJ archive exceeds the 30-page safety limit.'); }
            for ($i = 0; $i < max($required, count($pages)); ++$i) {
                $file = $this->pagePath($base, $i + 1);
                if ($i >= $required) {
                    unset($changes[$file]);
                    $deletions[] = $file;
                    continue;
                }
                $source = $pages[$i]['source'] ?? $pages[count($pages) - 1]['source'];
                $slice = array_splice($cards, 0, $i === 0 ? $firstCapacity : 10);
                $after = $this->replaceCardsAllowEmpty($source, $slice);
                if (!isset($pages[$i])) { $after = $this->newArchivePage($after, $i + 1, count($pages), $base); }
                if ($required !== count($pages)) { $after = $this->rewritePager($after, $base, $i + 1, $required); }
                if (isset($pages[$i]) && !isset($tagShells[$base])) {
                    if ($after !== $this->read($file)) { $changes[$file] = $after; }
                } else { $creations[$file] = $after; }
            }
        }
        $feedPath = 'feed/index.xml';
        $feed = $this->read($feedPath);
        $feedMatches = 0;
        $updatedFeed = preg_replace_callback('~<item\\b[^>]*>[\\s\\S]*?</item>~',
            function ($m) use ($canonical, $title, $summary, $body, $titleChanged, $summaryChanged, $bodyChanged, $oldMemberships, $newMemberships, &$feedMatches) {
                if (!preg_match('~<link>(.*?)</link>~s', $m[0], $link)
                    || html_entity_decode(trim($link[1]), ENT_XML1 | ENT_QUOTES, 'UTF-8') !== $canonical) { return $m[0]; }
                ++$feedMatches;
                $item = $m[0];
                foreach (['title' => $title, 'description' => $summary, 'content:encoded' => $body] as $tag => $text) {
                    if (!['title' => $titleChanged, 'description' => $summaryChanged, 'content:encoded' => $bodyChanged][$tag]) { continue; }
                    $item = preg_replace_callback('~<' . $tag . '>(.*?)</' . $tag . '>~s',
                        static fn () => '<' . $tag . '>' . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</' . $tag . '>', $item);
                }
                if ($oldMemberships !== $newMemberships) {
                    $item = preg_replace('~<category\\b[^>]*>.*?</category>~s', '', $item);
                    $categories = '';
                    foreach ($newMemberships as $base) {
                        $label = str_starts_with($base, 'tag/') ? ucwords(str_replace('-', ' ', substr($base, 4))) : $this->categoryLabel($base);
                        $categories .= '<category>' . htmlspecialchars($label, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</category>';
                    }
                    $item = str_replace('</item>', $categories . '</item>', $item);
                }
                return $item;
            }, $feed);
        if ($feedMatches > 1) { throw new Problem('RSS contains duplicate article entries.'); }
        if ($updatedFeed !== $feed) { $changes[$feedPath] = $updatedFeed; }
        $sitemapPath = 'wp-sitemap-posts-post-1.xml';
        $sitemap = $this->read($sitemapPath);
        $sitemapMatches = 0;
        $modified = ArticleEditing::value($html, '//meta[@property="article:modified_time"]/@content');
        $updatedSitemap = preg_replace_callback('~<url>[\\s\\S]*?</url>~',
            static function ($m) use ($canonical, $modified, &$sitemapMatches) {
                if (!preg_match('~<loc>(.*?)</loc>~s', $m[0], $loc)
                    || html_entity_decode(trim($loc[1]), ENT_XML1 | ENT_QUOTES, 'UTF-8') !== $canonical) { return $m[0]; }
                ++$sitemapMatches;
                $lastmod = '<lastmod>' . self::escape($modified) . '</lastmod>';
                return str_contains($m[0], '<lastmod>') ? preg_replace('~<lastmod>.*?</lastmod>~s', $lastmod, $m[0])
                    : str_replace('</url>', $lastmod . '</url>', $m[0]);
            }, $sitemap);
        if ($sitemapMatches !== 1) { throw new Problem('Sitemap needs exactly one existing article entry.'); }
        if ($updatedSitemap !== $sitemap) { $changes[$sitemapPath] = $updatedSitemap; }
        $indexPath = 'assets/data/osj-search-index-v1.json';
        $indexText = $this->read($indexPath);
        try { $index = json_decode($indexText, true, flags: JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new Problem('OSJ search index is not valid JSON.'); }
        if (($index['version'] ?? null) !== 1 || !is_array($index['articles'] ?? null) || !array_is_list($index['articles'])) {
            throw new Problem('OSJ search index schema changed.');
        }
        $indexMatches = 0;
        $beforeIndex = $index;
        foreach ($index['articles'] as &$record) {
            if (($record['url'] ?? null) === $url) {
                ++$indexMatches;
                $record['title'] = $title;
                $record['description'] = $summary;
                $record['content'] = mb_substr(trim(preg_replace('/\\s+/u', ' ', html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), 0, 50000, 'UTF-8');
            }
        }
        unset($record);
        if ($indexMatches !== 1) { throw new Problem('Search index needs exactly one existing article entry.'); }
        if ($index !== $beforeIndex) {
            $changes[$indexPath] = json_encode($index, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        $replacements = [];
        foreach ($changes as $file => $content) {
            $replacements[] = ['path' => $file, 'content' => $content, 'expectedSha256' => hash('sha256', $this->read($file))];
        }
        return ['replacements' => $replacements, 'newFiles' => $creations, 'deletedFiles' => $deletions,
            'tagArchives' => $tagArchives, 'newTagArchives' => array_keys($tagShells)];
    }

    /** Paths are derived from the main article's classes, never from arbitrary links. */
    private function managedTags(array $memberships): array
    {
        if ($this->tagTemplate === null) { return []; }
        $tags = array_values(array_unique(array_filter($memberships, static fn ($base) => str_starts_with($base, 'tag/'))));
        if (count($tags) > 100) { throw new Problem('Too many tag archives in one publication.'); }
        foreach ($tags as $base) {
            if (!preg_match('~^tag/[a-z0-9]+(?:-[a-z0-9]+)*$~D', $base) || strlen(basename($base)) > 80) {
                throw new Problem('Invalid tag archive slug.');
            }
        }
        return $tags;
    }

    /** Render missing tag indexes in memory and stage one sitemap update for the whole request. */
    private function newTagShells(string $html, array $tags, array $previous, array &$changes): array
    {
        $missing = array_filter($tags, fn ($base) => !$this->exists($base . '/index.html'));
        if (!$missing) { return []; }

        $xp = ArticleEditing::document($html);
        $links = $xp->query(self::ARTICLE . '//footer//*[contains(concat(" ",normalize-space(@class)," ")," post-tags ")]'
            . '//a[contains(concat(" ",normalize-space(@rel)," ")," tag ")]');
        $labels = [];
        foreach ($links as $link) {
            $href = $link->getAttribute('href');
            if (str_starts_with($href, $this->siteUrl . '/')) { $href = substr($href, strlen($this->siteUrl)); }
            if (preg_match('~^/(tag/[a-z0-9]+(?:-[a-z0-9]+)*)/$~D', $href, $match)) {
                $labels[$match[1]][] = trim($link->textContent);
            }
        }

        $template = $this->read($this->tagTemplate);
        if (!str_contains($template, '{{tag}}') || !str_contains($template, '{{canonical}}')
            || !preg_match('~<title>[^<]+&#8211; [^<]+</title>~', $template)
            || !preg_match('~<body class="[^"]*">~', $template)
            || substr_count($template, 'class="timeline-list"') !== 1
            || !preg_match('~<div class="timeline-list">\s*</div>~', $template)
            || str_contains($template, '<article class="timeline-item')
            || substr_count($template, '<nav class="navigation pagination"') !== 1) {
            throw new Problem('Tag template needs an archive title, body class, label, canonical URL, empty timeline and pagination.');
        }
        $map = $this->read(self::TAG_SITEMAP);
        $shells = [];
        $bytes = 0;
        foreach ($missing as $base) {
            if (in_array($base, $previous, true) || file_exists($this->root . '/' . $base) || is_link($this->root . '/' . $base)) {
                throw new Problem("Cannot recreate a missing or occupied tag archive: $base");
            }
            if (count($labels[$base] ?? []) !== 1 || !preg_match('/^[^\p{Cc}]{1,100}$/uD', $labels[$base][0])) {
                throw new Problem("New tag needs one matching footer link and label: $base");
            }
            $url = '/' . $base . '/';
            $shell = strtr($template, ['{{tag}}' => self::escape($labels[$base][0]),
                '{{slug}}' => basename($base), '{{canonical}}' => self::escape($this->siteUrl . $url)]);
            $bytes += strlen($shell);
            if ($bytes > 4194304) {
                throw new Problem('New tag templates exceed the OSJ publication size limit.');
            }
            $canonical = ArticleEditing::document($shell)->query('//head/link[@rel="canonical"]/@href');
            if ($canonical->length !== 1 || $canonical->item(0)->nodeValue !== $this->siteUrl . $url) {
                throw new Problem('Tag template needs one matching canonical link.');
            }
            $shells[$base] = $shell;
            $map = $this->sitemap($map, $url);
        }
        $changes[self::TAG_SITEMAP] = $map;
        return $shells;
    }

    private function memberships(string $html, string $articlePath, array $editableFiles): array
    {
        [, , $listingBase] = $this->article($articlePath);
        $knownBases = [$listingBase];
        foreach ($editableFiles as $file) {
            if (str_ends_with($file, '/index.html')) { $knownBases[] = dirname($file); }
        }
        $class = ArticleEditing::value($html, self::ARTICLE . '/@class');
        $paths = [];
        foreach (preg_split('/\\s+/', $class) as $token) {
            if (preg_match('/^(category|tag)-([a-z0-9][a-z0-9-]*)$/D', $token, $match)) {
                $base = $match[1] === 'tag' ? 'tag/' . $match[2] : $match[2];
                if ($match[1] === 'category' && !isset(self::CATEGORIES[$match[2]])) {
                    $candidates = array_values(array_unique(array_filter($knownBases,
                        fn ($candidate) => !str_starts_with($candidate, 'tag/') && basename($candidate) === $match[2]
                            && $this->exists($candidate . '/index.html')
                            && str_contains($this->read($candidate . '/index.html'), 'class="timeline-list"'))));
                    if (count($candidates) === 1) { $base = $candidates[0]; }
                }
                $paths[] = $base;
            }
        }
        return array_values(array_unique($paths));
    }

    private function cardMatches(string $card, string $url): bool
    {
        foreach (ArticleEditing::document($card)->query('//a/@href') as $href) {
            if (in_array($href->nodeValue, [$url, $this->siteUrl . $url], true)) { return true; }
        }
        return false;
    }

    private function replaceCardsAllowEmpty(string $source, array $cards): string
    {
        if ($cards !== [] && str_contains($source, '<article class="timeline-item')) { return $this->replaceCards($source, $cards); }
        if ($cards !== []) {
            $span = ArticleEditing::element($source, 'div', 'timeline-list') ?? throw new Problem('Timeline container is missing.');
            return substr($source, 0, $span[3]) . implode("\n", $cards) . substr($source, $span[3]);
        }
        return preg_replace('~<article class="timeline-item\\b[\\s\\S]*?</article>~', '', $source);
    }

    private function editArchives(string $articlePath, string $original, string $html,
        array $oldMemberships, array $newMemberships): array
    {
        $paths = [];
        [$category, , $listingBase] = $this->article($articlePath);
        // Follow the edited article's memberships, never enumerate every tag or
        // author on the site. Explicit editable files remain additional candidates.
        $bases = ['', $category, $listingBase, ...$oldMemberships, ...$newMemberships];
        foreach ([$original, $html] as $document) {
            foreach (ArticleEditing::document($document)->query('//a[contains(concat(" ",normalize-space(@rel)," ")," author ")]/@href') as $href) {
                $url = $href->nodeValue;
                if (str_starts_with($url, $this->siteUrl . '/')) { $url = substr($url, strlen($this->siteUrl)); }
                if (preg_match('~^/(author/[a-z0-9][a-z0-9-]*)/(?:index\\.html)?$~D', $url, $match)) {
                    $bases[] = $match[1];
                }
            }
        }
        $bases = array_values(array_unique($bases));
        if (count($bases) > 200) { throw new Problem('OSJ archive discovery exceeds its safety limit.'); }
        foreach ($bases as $base) {
            $first = ($base === '' ? '' : $base . '/') . 'index.html';
            if (!$this->exists($first) || !str_contains($this->read($first), 'class="timeline-list"')) { continue; }
            array_push($paths, ...$this->listingPages($base));
        }
        return $paths;
    }

    /**
     * Return read-only replacements. No public file is touched before owner approval.
     * Existing archive capacities are retained; refuse to silently drop an older card.
     */
    public function plan(string $articlePath, string $html): array
    {
        [$category, $url, $listingBase] = $this->article($articlePath);
        $title = $this->capture($html, '~<h1 class="entry-title">(.+?)</h1>~s', 'article heading');
        $description = $this->capture($html, '~<meta name="description" content="([^"]+)">~', 'description');
        $canonical = $this->capture($html, '~<link rel="canonical" href="([^"]+)" />~', 'canonical');
        if (html_entity_decode($canonical, ENT_QUOTES | ENT_HTML5, 'UTF-8') !== $this->siteUrl . $url) {
            throw new Problem('OSJ canonical URL does not match the article path.');
        }
        if (!str_contains($html, '<header class="site-header">')
            || !str_contains($html, '<footer class="site-footer">')
            || !preg_match('~<div class="entry-content">~', $html)
            || !preg_match('~<time datetime="([^"]+)"~', $html, $time)) {
            throw new Problem('OSJ article must use the full site theme, content and published date.');
        }
        $date = new \DateTimeImmutable($time[1]);
        $entry = html_entity_decode(strip_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $summary = html_entity_decode($description, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $bodyHtml = ArticleEditing::content($html);
        if (trim($bodyHtml) === '') {
            throw new Problem('No full OSJ article content for RSS or search.');
        }
        $bodyText = html_entity_decode(strip_tags($bodyHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $new = [];
        $creations = [];
        $bases = ['' => 'h3', $category => 'h2'];
        if ($listingBase !== $category && $this->exists($listingBase . '/index.html')
            && str_contains($this->read($listingBase . '/index.html'), 'class="timeline-list"')) {
            $bases[$listingBase] = 'h2';
        }
        $tagArchives = $this->tagTemplate === null ? [] : $this->managedTags($this->memberships($html, $articlePath, []));
        $tagShells = $this->newTagShells($html, $tagArchives, [], $new);
        foreach ($tagArchives as $base) { $bases[$base] = 'h2'; }
        foreach ($bases as $base => $heading) {
            $paths = isset($tagShells[$base]) ? [] : $this->listingPages($base);
            $pages = isset($tagShells[$base])
                ? [['path' => $this->pagePath($base, 1), 'before' => $tagShells[$base], 'count' => 0]] : [];
            $allCards = [];
            foreach ($paths as $path) {
                [$old, $cards] = $this->timelineCards($path,
                    allowEmpty: $path === $this->pagePath($base, 1) && in_array($base, $tagArchives, true));
                $pages[] = ['path' => $path, 'before' => $old, 'count' => count($cards)];
                array_push($allCards, ...$cards);
            }
            $escUrl = self::escape($url);
            foreach ($allCards as $card) {
                if ($this->cardMatches($card, $url)) {
                    throw new Problem('OSJ listing already contains the proposed article: ' . $url);
                }
            }
            $newCard = '<article class="timeline-item post type-post status-publish format-standard hentry category-' . $category . '">'
                . '<div class="timeline-marker-wrap"><time class="timeline-date" datetime="' . self::escape($time[1]) . '">'
                . $date->format('j M Y') . '</time><span class="timeline-dot" aria-hidden="true"></span></div>'
                . '<div class="timeline-content">'
                . ($base === '' ? '<a class="category-label" href="/' . $listingBase . '/">' . self::escape($this->categoryLabel($listingBase)) . '</a>' : '')
                . '<' . $heading . ' class="timeline-title"><a href="' . $escUrl . '">' . self::escape($entry) . '</a></' . $heading . '>'
                . '<p class="timeline-excerpt">' . self::escape($summary) . '</p></div></article>';
            array_unshift($allCards, $newCard);
            $perFirst = max(10, $pages[0]['count']);
            $requiredPages = 1 + (int) ceil(max(0, count($allCards) - $perFirst) / 10);
            if ($requiredPages > 30) {
                throw new Problem('OSJ archive has exceeded the supported 30-page safety limit.');
            }
            for ($i = 0; $i < $requiredPages; ++$i) {
                $present = isset($pages[$i]);
                $path = $present ? $pages[$i]['path'] : $this->pagePath($base, $i + 1);
                $template = $present ? $pages[$i]['before'] : $pages[count($pages) - 1]['before'];
                $capacity = $i === 0 ? $perFirst : 10;
                $slice = array_splice($allCards, 0, $capacity);
                if ($slice === []) {
                    throw new Problem('OSJ generated an empty archive page.');
                }
                $after = $this->replaceCardsAllowEmpty($template, $slice);
                if (!$present) {
                    $after = $this->newArchivePage($after, $i + 1, count($pages), $base);
                }
                if ($requiredPages !== count($pages)) {
                    $after = $this->rewritePager($after, $base, $i + 1, $requiredPages);
                }
                if ($present && !isset($tagShells[$base])) {
                    if ($after !== $template) {
                        $new[$path] = $after;
                    }
                } else {
                    $creations[$path] = $after;
                }
            }
            if ($allCards !== []) {
                throw new Problem('OSJ pagination dropped an article; refusing publication.');
            }
        }
        $feedPath = 'feed/index.xml';
        $feed = $this->read($feedPath);
        $new[$feedPath] = $this->feed($feed, $url, $entry, $summary, $date, $bodyHtml);
        $sitemapPath = 'wp-sitemap-posts-post-1.xml';
        $sitemap = $this->read($sitemapPath);
        $new[$sitemapPath] = $this->sitemap($sitemap, $url, $date);
        $indexPath = 'assets/data/osj-search-index-v1.json';
        $index = $this->read($indexPath);
        $new[$indexPath] = $this->searchIndex($index, $url, $entry, $summary, $bodyText);
        $replacements = [];
        foreach ($new as $path => $content) {
            $before = $this->read($path);
            $replacements[] = ['path' => $path, 'content' => $content, 'expectedSha256' => hash('sha256', $before)];
        }
        return ['replacements' => $replacements, 'newFiles' => $creations,
            'tagArchives' => $tagArchives, 'newTagArchives' => array_keys($tagShells)];
    }

    private function pagePath(string $base, int $page): string
    {
        return ($base === '' ? '' : $base . '/') . ($page === 1 ? 'index.html' : "page/$page/index.html");
    }

    private function newArchivePage(string $html, int $page, int $previousPageCount, string $base): string
    {
        // Use a real, existing archive page as a shell, keeping its CSS, navigation and footer.
        $from = $previousPageCount;
        if ($from >= 2) {
            $html = preg_replace('~(&#8211;\s*)Page\s+' . $from . '(?=\s*&#8211;)~',
                '$1Page ' . $page, $html, 1) ?? $html;
            $html = preg_replace_callback('~<body class="[^"]*">~',
                static fn (array $m): string => str_replace('paged-' . $from, 'paged-' . $page, $m[0]), $html, 1)
                ?? throw new Problem('Unable to update archive page classes.');
        } else {
            $html = self::replaceOne($html, '~<title>([^<]+&#8211; )~', '<title>$1Page ' . $page . ' &#8211; ');
            $html = self::replaceOne($html, '~<body class="([^"]*)">~',
                '<body class="$1 paged paged-' . $page . '">');
        }
        $canonical = self::escape($this->siteUrl . '/' . substr($this->pagePath($base, $page), 0, -strlen('index.html')));
        $link = '<link rel="canonical" href="' . $canonical . '" />';
        $pattern = '~<link\b[^>]*rel=["\x27]canonical["\x27][^>]*>~i';
        $html = preg_match($pattern, $html)
            ? self::replaceOne($html, $pattern, $link)
            : self::replaceOne($html, '~</head>~i', $link . "\n</head>");
        $title = $this->capture($html, '~<title>([^<]+)</title>~', 'archive page title');
        $html = preg_replace_callback('~(<meta (?:property="og:title"|name="twitter:title") content=")[^"]+~',
            static fn (array $m): string => $m[1] . $title, $html)
            ?? throw new Problem('Unable to update archive social title.');
        $html = preg_replace_callback('~(<meta property="og:url" content=")[^"]+~',
            static fn (array $m): string => $m[1] . $canonical, $html)
            ?? throw new Problem('Unable to update archive social URL.');
        // A copied static page must not inherit another page's saved counter.
        $html = preg_replace('~Page hits:\s*[\d,]+~', 'Page hits: 0', $html) ?? $html;
        $html = preg_replace('~Page loaded in:\s*[\d.]+s~', 'Page loaded in: 0.000s', $html) ?? $html;
        return $html;
    }

    private function rewritePager(string $html, string $base, int $current, int $total): string
    {
        if ($base === '') {
            $pattern = '~<nav class="pagination latest-posts-pagination"[^>]*>[\s\S]*?</nav>~';
            $inside = '';
        } else {
            $pattern = '~<nav class="navigation pagination"[^>]*>[\s\S]*?</nav>~';
            if (str_starts_with($base, 'tag/') && $total === 2 && !preg_match($pattern, $html)) {
                $pattern = '~<div class="pagination">\s*</div>~';
            }
            $inside = '<h2 class="screen-reader-text">Posts pagination</h2><div class="nav-links">';
        }
        $link = fn (int $page): string => $page === 1 ? '/' . ($base === '' ? '' : $base . '/')
            : '/' . ($base === '' ? '' : $base . '/') . 'page/' . $page . '/';
        $items = [];
        if ($current > 1) {
            $items[] = '<a class="prev page-numbers" href="' . $link($current - 1) . '">Previous</a>';
        }
        for ($page = 1; $page <= $total; ++$page) {
            $items[] = $current === $page
                ? '<span aria-current="page" class="page-numbers current">' . $page . '</span>'
                : '<a class="page-numbers" href="' . $link($page) . '">' . $page . '</a>';
        }
        if ($current < $total) {
            $items[] = '<a class="next page-numbers" href="' . $link($current + 1) . '">Next</a>';
        }
        $nav = $base === '' ? '<nav class="pagination latest-posts-pagination" aria-label="Latest posts pagination">'
            : '<nav class="navigation pagination" aria-label="Posts pagination">';
        return self::replaceOne($html, $pattern, $nav . $inside . implode("\n", $items)
            . ($base === '' ? '' : '</div>') . '</nav>');
    }

    private function listingPages(string $base): array
    {
        $first = ($base === '' ? '' : $base . '/') . 'index.html';
        $this->read($first);
        $paths = [$first];
        for ($page = 2; $page <= 30; ++$page) {
            $path = ($base === '' ? '' : $base . '/') . "page/$page/index.html";
            if (!$this->exists($path)) {
                // A gap is suspicious; do not create pages or invent new pagination links.
                for ($future = $page + 1; $future <= $page + 2; ++$future) {
                    if ($this->exists(($base === '' ? '' : $base . '/') . "page/$future/index.html")) {
                        throw new Problem("OSJ archive pagination has a missing page: $path");
                    }
                }
                break;
            }
            $paths[] = $path;
        }
        return $paths;
    }

    private function timelineCards(string $path, bool $allowEmpty = false): array
    {
        $source = $this->read($path);
        if ($allowEmpty && substr_count($source, 'class="timeline-list"') === 1
            && preg_match('~<div class="timeline-list">\s*</div>~', $source)
            && !str_contains($source, '<article class="timeline-item')) {
            return [$source, []];
        }
        if (substr_count($source, 'class="timeline-list"') !== 1
            || preg_match_all('~<article class="timeline-item\b[\s\S]*?</article>~', $source, $matches) < 1) {
            throw new Problem("OSJ archive format is unexpected: $path");
        }
        return [$source, $matches[0]];
    }

    private function replaceCards(string $html, array $cards): string
    {
        if (!preg_match_all('~<article class="timeline-item\b[\s\S]*?</article>~', $html, $matches, PREG_OFFSET_CAPTURE)) {
            throw new Problem('OSJ archive has no timeline cards.');
        }
        $first = $matches[0][0][1];
        $last = $matches[0][count($matches[0]) - 1];
        $end = $last[1] + strlen($last[0]);
        return substr($html, 0, $first) . implode("\n", $cards) . substr($html, $end);
    }

    private function feed(string $xml, string $url, string $title, string $summary, \DateTimeImmutable $date, string $body): string
    {
        $full = $this->siteUrl . $url;
        if (str_contains($xml, '<link>' . self::escape($full) . '</link>')) {
            throw new Problem('RSS already contains this article.');
        }
        $entries = [];
        preg_match_all('~<item>[\s\S]*?</item>~', $xml, $entries, PREG_OFFSET_CAPTURE);
        if (count($entries[0]) < 1) {
            throw new Problem('RSS contains no existing item list.');
        }
        $esc = fn (string $text): string => htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $item = '<item><title>' . $esc($title) . '</title><link>' . $esc($full)
            . '</link><guid isPermaLink="true">' . $esc($full) . '</guid><pubDate>'
            . $date->setTimezone(new \DateTimeZone('UTC'))->format('D, d M Y H:i:s +0000')
            . '</pubDate><dc:creator>Lars Jansen</dc:creator><description>'
            . $esc($summary) . '</description><content:encoded>' . $esc($body) . '</content:encoded></item>';
        $first = $entries[0][0][1];
        $last = $entries[0][count($entries[0]) - 1];
        $end = $last[1] + strlen($last[0]);
        $items = array_map(fn ($m) => $m[0], $entries[0]);
        array_unshift($items, $item);
        $items = array_slice($items, 0, count($entries[0]));
        $updated = substr($xml, 0, $first) . implode("\n    ", $items) . substr($xml, $end);
        $document = new \DOMDocument();
        if (!@$document->loadXML($updated, LIBXML_NONET)) {
            throw new Problem('Generated OSJ RSS XML is invalid.');
        }
        return $updated;
    }

    private function sitemap(string $xml, string $url, ?\DateTimeImmutable $date = null): string
    {
        $canonical = $this->siteUrl . $url;
        $document = new \DOMDocument();
        if (!@$document->loadXML($xml, LIBXML_NONET) || $document->documentElement?->localName !== 'urlset'
            || $document->documentElement->namespaceURI !== 'http://www.sitemaps.org/schemas/sitemap/0.9') {
            throw new Problem('Existing OSJ sitemap is invalid.');
        }
        foreach ($document->getElementsByTagNameNS($document->documentElement->namespaceURI, 'loc') as $location) {
            if (trim($location->textContent) === $canonical) {
                throw new Problem('Sitemap already contains this URL.');
            }
        }
        $loc = self::escape($canonical);
        $entry = '<url><loc>' . $loc . '</loc>'
            . ($date === null ? '' : '<lastmod>' . $date->format(DATE_ATOM) . '</lastmod>') . '</url>';
        $updated = self::replaceOne($xml, '~(<urlset\b[^>]*>)~', '$1' . "\n  " . $entry);
        if (!@$document->loadXML($updated, LIBXML_NONET)) {
            throw new Problem('Generated OSJ sitemap XML is invalid.');
        }
        return $updated;
    }

    private function searchIndex(string $json, string $url, string $title, string $description, string $body): string
    {
        try {
            $index = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new Problem('OSJ search index is not valid JSON.');
        }
        if (($index['version'] ?? null) !== 1 || !is_array($index['articles'] ?? null) || !array_is_list($index['articles'])) {
            throw new Problem('OSJ search index schema changed.');
        }
        foreach ($index['articles'] as $existing) {
            if (($existing['url'] ?? '') === $url) {
                throw new Problem('Search index already contains the article.');
            }
        }
        array_unshift($index['articles'], ['url' => $url, 'title' => $title,
            'description' => $description, 'content' => mb_substr(trim(preg_replace('/\s+/u', ' ', $body) ?? $body), 0, 50000, 'UTF-8')]);
        // Preserve literal code samples in JSON without producing raw PHP/SSI markers.
        // On decode, \u003C and \u003E are the original characters again.
        return json_encode($index, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function article(string $path): array
    {
        if (!preg_match('~^([a-z][a-z0-9-]*)/(?:[a-z0-9][a-z0-9-]*/){1,3}index\.html$~D', $path, $match)
            || !isset(self::CATEGORIES[$match[1]])) {
            throw new Problem('OSJ article path must be category[/subcategory]/slug/index.html.');
        }
        $parent = dirname(dirname($path));
        return [$match[1], '/' . substr($path, 0, -strlen('index.html')), $parent];
    }

    private function categoryLabel(string $base): string
    {
        $segments = explode('/', $base);
        return count($segments) === 1 ? self::CATEGORIES[$segments[0]]
            : ucwords(str_replace('-', ' ', end($segments)));
    }

    private function exists(string $path): bool
    {
        $absolute = $this->root . '/' . $path;
        return is_file($absolute) && !is_link($absolute);
    }

    private function read(string $path): string
    {
        if (!preg_match('~^(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.(?:html|xml|json)$~D', $path)) {
            throw new Problem('Invalid OSJ file path.');
        }
        $part = $this->root;
        foreach (explode('/', $path) as $segment) {
            $part .= '/' . $segment;
            if (is_link($part)) { throw new Problem('Symbolic links are forbidden in OSJ source paths.'); }
        }
        $absolute = realpath($this->root . '/' . $path);
        $absolute = $absolute === false ? false : str_replace('\\', '/', $absolute);
        if ($absolute === false || !str_starts_with($absolute, $this->root . '/')
            || !is_file($absolute) || is_link($this->root . '/' . $path)
            || (lstat($absolute)['nlink'] ?? 0) !== 1) {
            throw new Problem("OSJ source file is missing or unsafe: $path");
        }
        $bytes = @file_get_contents($absolute);
        if (!is_string($bytes) || $bytes === '' || strlen($bytes) > 2097152) {
            throw new Problem("OSJ source file is unreadable or exceeds 2 MB: $path");
        }
        return $bytes;
    }

    private function capture(string $html, string $pattern, string $label): string
    {
        if (preg_match($pattern, $html, $match) !== 1) {
            throw new Problem("OSJ article is missing $label.");
        }
        return $match[1];
    }

    private static function description(string $body): string
    {
        $plain = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = trim(preg_replace('/\s+/u', ' ', $plain) ?? $plain);
        return mb_substr($plain, 0, 160, 'UTF-8');
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function replaceOne(string $html, string $pattern, string $replacement): string
    {
        if (preg_match_all($pattern, $html) !== 1) {
            throw new Problem('OSJ template has an unexpected number of metadata fields.');
        }
        $updated = preg_replace_callback($pattern, static fn (array $m): string => str_replace('$1', $m[1] ?? '', $replacement), $html, 1);
        if (!is_string($updated)) {
            throw new Problem('Unable to render OSJ template.');
        }
        return $updated;
    }
}
