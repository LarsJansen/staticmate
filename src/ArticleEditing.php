<?php
declare(strict_types=1);

namespace StaticMate;

/** Small source-preserving edits; DOM is used for inspection, never whole-page serialization. */
final class ArticleEditing
{
    private const IDENTITY_FIELDS = ['@type', '@id', 'url', 'mainEntityOfPage',
        'identifier', 'datePublished', 'author'];

    public static function document(string $html): \DOMXPath
    {
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $ok = $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$ok) {
            throw new Problem('Article HTML is invalid.');
        }
        return new \DOMXPath($doc);
    }

    public static function value(string $html, string $query): string
    {
        return (string) self::document($html)->evaluate('string(' . $query . ')');
    }

    public static function validate(string $html): void
    {
        if (!preg_match(Site::HEAD_OPENING, $html)
            || (self::document($html)->query('//article')->length !== 1 && self::element($html, 'div', 'entry-content') === null)) {
            throw new Problem('Editing is restricted to an article document with an explicit head.');
        }
    }

    /** Locate one balanced source element without reformatting surrounding bytes. */
    public static function element(string $html, string $tag, string $class): ?array
    {
        $pattern = '~<' . $tag . '\\b(?:[^>"\x27]|"[^"]*"|\x27[^\x27]*\x27)*>~i';
        preg_match_all($pattern, $html, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$opening, $start]) {
            if (!preg_match('~\\bclass\\s*=\\s*(["\x27])(.*?)\\1~is', $opening, $attr)
                || !in_array($class, preg_split('/\\s+/', $attr[2]), true)) {
                continue;
            }
            $openEnd = $start + strlen($opening);
            preg_match_all('~</?' . $tag . '\\b(?:[^>"\x27]|"[^"]*"|\x27[^\x27]*\x27)*>~i',
                $html, $tokens, PREG_OFFSET_CAPTURE, $openEnd);
            $depth = 1;
            foreach ($tokens[0] as [$token, $offset]) {
                $depth += str_starts_with($token, '</') ? -1 : 1;
                if ($depth === 0) {
                    return [$start, $offset + strlen($token), $openEnd, $offset];
                }
            }
            throw new Problem('Article element is not balanced.');
        }
        return null;
    }

    public static function patch(string $html, array $patches): string
    {
        if (!array_is_list($patches) || count($patches) > 64) {
            throw new Problem('Use up to 64 exact patches.');
        }
        foreach ($patches as $patch) {
            $patch = (array) $patch;
            if (!is_string($patch['find'] ?? null) || $patch['find'] === ''
                || !is_string($patch['replace'] ?? null) || substr_count($html, $patch['find']) !== 1) {
                throw new Problem('Each patch must match exactly once; reopen/read the preview before retrying.');
            }
            $html = str_replace($patch['find'], $patch['replace'], $html);
        }
        return $html;
    }

    public static function body(string $html, string $body): string
    {
        $span = self::element($html, 'div', 'entry-content')
            ?? throw new Problem('Markdown editing needs an entry-content region. Use targeted patches or full html.');
        return substr($html, 0, $span[2]) . $body . substr($html, $span[3]);
    }

    public static function content(string $html): string
    {
        $span = self::element($html, 'div', 'entry-content');
        return $span === null ? '' : substr($html, $span[2], $span[3] - $span[2]);
    }

    public static function metadata(string $html, array $metadata): string
    {
        if (array_diff(array_keys($metadata), ['title', 'description']) !== []) {
            throw new Problem('Metadata supports title and description. Use exact patches for other article fields.');
        }
        foreach ($metadata as $key => $value) {
            if (!is_string($value) || trim($value) === '' || strlen($value) > ($key === 'title' ? 300 : 2000)) {
                throw new Problem('Supply bounded non-empty title/description text.');
            }
            if ($key === 'title') {
                $span = self::element($html, 'h1', 'entry-title');
                if ($span !== null) {
                    $html = substr($html, 0, $span[2]) . self::escape($value) . substr($html, $span[3]);
                } elseif (preg_match_all('~<h1\\b[^>]*>.*?</h1>~is', $html) === 1) {
                    $html = preg_replace_callback('~(<h1\\b[^>]*>).*?(</h1>)~is', static fn ($m) => $m[1] . self::escape($value) . $m[2], $html, 1);
                } else { throw new Problem('Article needs one unambiguous title heading.'); }
                $html = preg_replace_callback('~(<title>)(.*?)(</title>)~is', static function ($m) use ($value) {
                    $suffix = preg_match('~( (?:&#8211;|–|-|\|) Old Stack Journal)$~u', $m[2], $s) ? $s[1] : '';
                    return $m[1] . self::escape($value) . $suffix . $m[3];
                }, $html);
                foreach (['og:title', 'twitter:title'] as $name) {
                    $html = self::meta($html, $name, $value);
                }
            } else {
                foreach (['description', 'og:description', 'twitter:description'] as $name) {
                    $html = self::meta($html, $name, $value);
                }
            }
        }
        return self::schema($html, static function ($node) use ($metadata) {
            if (isset($metadata['title'])) { $node['headline'] = $metadata['title']; }
            if (isset($metadata['description'])) { $node['description'] = $metadata['description']; }
            return $node;
        });
    }

    public static function meta(string $html, string $name, ?string $value): string
    {
        $found = false;
        $html = preg_replace_callback('~<meta\\b(?:[^>"\x27]|"[^"]*"|\x27[^\x27]*\x27)*>~i',
            static function ($m) use ($name, $value, &$found) {
                if (!preg_match('~\\b(?:name|property)\\s*=\\s*(["\x27])' . preg_quote($name, '~') . '\\1~i', $m[0])) {
                    return $m[0];
                }
                if ($found || $value === null) { return ''; }
                $found = true;
                return '<meta ' . (str_starts_with($name, 'og:') || str_starts_with($name, 'article:') ? 'property' : 'name')
                    . '="' . self::escape($name) . '" content="' . self::escape($value) . '">';
            }, $html);
        if (!$found && $value !== null) {
            $tag = '<meta ' . (str_starts_with($name, 'og:') || str_starts_with($name, 'article:') ? 'property' : 'name')
                . '="' . self::escape($name) . '" content="' . self::escape($value) . '">' . "\n";
            $html = preg_replace_callback('~</head>~i', static fn ($m) => $tag . $m[0], $html, 1);
        }
        return $html;
    }

    private static function articleNode(array $node): bool
    {
        return array_intersect((array) ($node['@type'] ?? []), ['BlogPosting', 'Article', 'NewsArticle', 'TechArticle', 'WebPage']) !== [];
    }

    public static function schema(string $html, callable $change): string
    {
        return preg_replace_callback('~(<script\\b[^>]*type=["\x27]application/ld\\+json["\x27][^>]*>)(.*?)(</script>)~is',
            static function ($m) use ($change) {
                try { $data = json_decode($m[2], true, flags: JSON_THROW_ON_ERROR); }
                catch (\JsonException) { throw new Problem('Existing article structured data is invalid JSON.'); }
                $walk = static function ($node) use (&$walk, $change) {
                    if (!is_array($node)) { return $node; }
                    $hasProtectedIdentity = self::articleNode($node);
                    if ($hasProtectedIdentity) { $node = $change($node); }
                    foreach ($node as $key => $value) {
                        // Identity fields are compared in full, including nested
                        // references. Do not enrich a mainEntityOfPage WebPage
                        // reference as though it were an independent page node.
                        if (is_array($value) && (!$hasProtectedIdentity || !in_array($key, self::IDENTITY_FIELDS, true))) {
                            $node[$key] = $walk($value);
                        }
                    }
                    return $node;
                };
                $updated = $walk($data);
                if ($updated === $data) { return $m[0]; }
                return $m[1] . json_encode($updated, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                    | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . $m[3];
            }, $html);
    }

    public static function modified(string $html): string
    {
        $date = gmdate(DATE_ATOM);
        $html = self::meta($html, 'article:modified_time', $date);
        return self::schema($html, static function ($node) use ($date) { $node['dateModified'] = $date; return $node; });
    }

    private static function identity(string $html): array
    {
        $identities = [];
        self::schema($html, static function ($node) use (&$identities) {
            $identities[] = array_intersect_key($node, array_flip(self::IDENTITY_FIELDS));
            return $node;
        });
        $xp = self::document($html);
        $articleId = (string) $xp->evaluate('string((//article[.//div[contains(concat(" ",normalize-space(@class)," ")," entry-content ")]])[1]/@id)');
        if ($articleId === '') { $articleId = (string) $xp->evaluate('string((//article)[1]/@id)'); }
        $bodyClass = (string) $xp->evaluate('string(//body/@class)');
        preg_match_all('/\\bpostid-[0-9]+\\b/', $bodyClass, $postIds);
        $published = [];
        foreach ($xp->query('//time[not(contains(@class,"updated"))]/@datetime | //meta[@property="article:published_time"]/@content | //a[@rel="author"]/@href') as $node) {
            $published[] = $node->nodeValue;
        }
        $author = (string) $xp->evaluate('string((//*[contains(concat(" ",normalize-space(@class)," ")," entry-meta ")])[1])');
        foreach ($xp->query('//*[contains(concat(" ",normalize-space(@class)," ")," entry-meta ")]//time') as $time) {
            $author = str_replace($time->textContent, '', $author);
        }
        return [(string) $xp->evaluate('string(//link[@rel="canonical"]/@href)'), $published, $identities, $articleId, $postIds[0], trim($author)];
    }

    public static function preserveIdentity(string $original, string $html): void
    {
        if (self::identity($original) !== self::identity($html)) {
            throw new Problem('An edit must preserve canonical URL, original publication date, author and structured-data identity.');
        }
    }

    public static function featured(string $html, ?array $image, string $alt, string $origin): string
    {
        if (strlen($alt) > 2000 || !preg_match('//u', $alt)) {
            throw new Problem('Supply bounded UTF-8 image alt text.');
        }
        $span = self::element($html, 'div', 'featured-image');
        $block = $image === null ? '' : '<div class="featured-image"><img src="/' . self::escape($image['path'])
            . '" alt="' . self::escape($alt) . '" width="' . $image['width'] . '" height="' . $image['height']
            . '" class="attachment-large size-large wp-post-image" decoding="async"></div>';
        if ($span !== null) {
            $html = substr($html, 0, $span[0]) . $block . substr($html, $span[1]);
        } elseif ($image !== null) {
            $header = self::element($html, 'header', 'entry-header') ?? throw new Problem('OSJ article header is missing.');
            $html = substr($html, 0, $header[1]) . $block . substr($html, $header[1]);
        }
        $url = $image === null ? null : $origin . '/' . $image['path'];
        foreach (['og:image', 'og:image:url', 'og:image:secure_url', 'twitter:image', 'twitter:image:src'] as $key) { $html = self::meta($html, $key, $url); }
        foreach (['width', 'height', 'mime', 'alt'] as $key) {
            $name = $key === 'mime' ? 'type' : $key;
            $html = self::meta($html, 'og:image:' . $name, $image === null ? null : (string) ($key === 'alt' ? $alt : $image[$key]));
        }
        $html = self::meta($html, 'twitter:image:alt', $image === null ? null : $alt);
        $html = self::meta($html, 'twitter:card', $image === null ? 'summary' : 'summary_large_image');
        return self::schema($html, static function ($node) use ($image, $url) {
            if ($image === null) { unset($node['image'], $node['thumbnailUrl'], $node['primaryImageOfPage']); }
            else {
                $node['image'] = ['@type' => 'ImageObject', 'url' => $url,
                    'width' => $image['width'], 'height' => $image['height'], 'encodingFormat' => $image['mime']];
                if (isset($node['primaryImageOfPage'])) { $node['primaryImageOfPage'] = $node['image']; }
                if (isset($node['thumbnailUrl'])) { $node['thumbnailUrl'] = $url; }
            }
            return $node;
        });
    }

    public static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
