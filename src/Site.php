<?php
declare(strict_types=1);

namespace StaticMate;

use League\CommonMark\CommonMarkConverter;

final class Site
{
    private const TAG_END = <<<'REGEX'
(?:\s(?:[^>"']++|"[^"]*"|'[^']*')*)?>
REGEX;
    public const HEAD_OPENING = '~\A(?:\xEF\xBB\xBF)?(?:\s++|(?><!--.*?-->)|<!doctype\s[^>]*>)*'
        . '(?:<html' . self::TAG_END . ')?(?:\s++|(?><!--.*?-->))*<head' . self::TAG_END . '~is';
    public const MAX_INSPECT_LIMIT = 200;
    public const MAX_REPLACEMENTS = 100;
    private const DEFAULT_FILE_BYTES = 262144;
    private const MAX_FILE_BYTES = 2097152;
    private const MAX_PUBLICATION_BYTES = 4194304;
    private const READABLE = ['html', 'htm', 'css', 'js', 'xml', 'json', 'txt'];
    private const EDITABLE = ['html', 'htm', 'xml', 'json', 'txt'];
    private const SEGMENT = '[a-zA-Z0-9][a-zA-Z0-9_-]{0,79}';
    private readonly string $root;
    private readonly string $state;
    public readonly int $maxReplacements;
    private readonly int $maxFileBytes;
    private readonly int $maxPublicationBytes;
    private readonly int $maxImagesPerDraft;
    private readonly int $maxImageBytes;
    private readonly int $maxApprovalBytes;
    private readonly ApprovalStore $approvals;
    private readonly ?OsjPublishing $osj;
    private readonly bool $managePagination;
    private readonly ?string $tagTemplate;

    private readonly ?string $readGate;

    public function __construct(array $settings, private readonly string $reservedPath = '', ?ApprovalStore $approvals = null,
        private readonly ?ArticleDocument $document = null)
    {
        $count = $settings['max_replacements'] ?? 32;
        $fileBytes = $settings['max_file_bytes'] ?? self::DEFAULT_FILE_BYTES;
        $bytes = $settings['max_publication_bytes'] ?? 2097152;
        $imageCount = $settings['max_images_per_draft'] ?? 16;
        $imageBytes = $settings['max_image_bytes'] ?? 5242880;
        $approvalBytes = $settings['max_approval_bytes'] ?? 33554432;
        if (!is_int($count) || $count < 1 || $count > self::MAX_REPLACEMENTS
            || !is_int($fileBytes) || $fileBytes < 1 || $fileBytes > self::MAX_FILE_BYTES
            || !is_int($bytes) || $bytes < 1 || $bytes > self::MAX_PUBLICATION_BYTES
            || !is_int($imageCount) || $imageCount < 1 || $imageCount > 64
            || !is_int($imageBytes) || $imageBytes < 1 || $imageBytes > 20971520
            || !is_int($approvalBytes) || $approvalBytes < 1 || $approvalBytes > 134217728) {
            throw new Problem('max_replacements must be from 1 to 100, max_file_bytes from 1 to 2097152, '
                . 'max_publication_bytes from 1 to 4194304, max_images_per_draft from 1 to 64, '
                . 'max_image_bytes from 1 to 20971520, and max_approval_bytes from 1 to 134217728.');
        }
        $this->maxReplacements = $count;
        $this->maxFileBytes = $fileBytes;
        $this->maxPublicationBytes = $bytes;
        $this->maxImagesPerDraft = $imageCount;
        $this->maxImageBytes = $imageBytes;
        $this->maxApprovalBytes = $approvalBytes;
        $this->root = self::directory($settings['site_root'] ?? '');
        $this->state = self::directory($settings['state_dir'] ?? '');
        $root = strtolower($this->root) . '/';
        $state = strtolower($this->state) . '/';
        if (str_starts_with($state, $root) || str_starts_with($root, $state)) {
            throw new Problem('The site root and private state directory must be separate.');
        }
        if (stat($this->root)['dev'] !== stat($this->state)['dev']) {
            throw new Problem('The site root and private state must be on the same filesystem.');
        }
        $ttl = $settings['approval_request_ttl'] ?? 1800;
        if (!is_int($ttl)) {
            throw new Problem('approval_request_ttl must be from 60 to 86400 seconds.');
        }
        $this->approvals = $approvals ?? new ApprovalStore($this->state, ttl: $ttl);
        if (!in_array($settings['site_profile'] ?? null, [null, 'osj'], true)) {
            throw new Problem('Unsupported optional site publishing profile.');
        }
        $managePagination = $settings['osj_manage_pagination'] ?? false;
        if (!is_bool($managePagination) || ($managePagination && ($settings['site_profile'] ?? null) !== 'osj')) {
            throw new Problem('osj_manage_pagination requires a boolean and the OSJ profile when enabled.');
        }
        $this->managePagination = $managePagination;
        $template = $settings['osj_tag_template'] ?? null;
        if ($template !== null && (($settings['site_profile'] ?? null) !== 'osj' || !is_string($template)
            || !preg_match('~^(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.html$~D', $template))) {
            throw new Problem('osj_tag_template needs the OSJ profile and a site-relative HTML template path.');
        }
        $this->tagTemplate = $template;
        $this->readGate = $settings['publication_read_gate'] ?? null;
        if ($document !== null && ($settings['site_profile'] ?? null) !== null) {
            throw new Problem('Managed documents cannot be combined with a built-in profile.');
        }
        if ($this->readGate !== null
            && (!preg_match('~^(?:[A-Za-z]:[/\\\\]|/)~', $this->readGate) || !is_file($this->readGate))) {
            throw new Problem('Provision an absolute publication_read_gate file before starting.');
        }
        $this->osj = ($settings['site_profile'] ?? null) === 'osj'
            ? new OsjPublishing($this->root, (string) ($settings['site_url'] ?? ''),
                (string) ($settings['osj_template_article'] ?? 'notes-opinions/what-i-want-old-stack-journal-to-be/index.html'),
                (string) ($settings['osj_timezone'] ?? 'Pacific/Auckland'), $this->tagTemplate)
            : null;
    }

    public function osjPublishingEnabled(): bool
    {
        return $this->osj !== null;
    }

    public function inspectSite(string $directory = '', int $offset = 0, int $limit = self::MAX_INSPECT_LIMIT): array
    {
        if ($offset < 0 || $limit < 1 || $limit > self::MAX_INSPECT_LIMIT) {
            throw new Problem('Use a non-negative offset and a limit from 1 to ' . self::MAX_INSPECT_LIMIT . '.');
        }
        $absolute = $directory === '' ? $this->root : $this->sitePath($directory, true);
        $entries = [];
        foreach (new \FilesystemIterator($absolute) as $item) {
            $name = $item->getFilename();
            $isDir = $item->isDir();
            if (!$this->validPath($name, $isDir) || $item->isLink()) {
                continue;
            }
            if (!$isDir && (!$item->isFile() || !in_array($this->extension($name), self::READABLE, true)
                || lstat($item->getPathname())['nlink'] > 1)) {
                continue;
            }
            $entries[] = ['name' => $name, 'type' => $isDir ? 'directory' : 'file'];
        }
        usort($entries, fn ($a, $b) => strcmp($a['name'], $b['name']));
        $page = array_slice($entries, $offset, $limit);
        $next = $offset + count($page);
        $truncated = $next < count($entries);
        return ['directory' => $directory, 'entries' => $page, 'truncated' => $truncated,
            'nextOffset' => $truncated ? $next : null];
    }

    public function readFile(string $path): array
    {
        $this->requireExtension($path, self::READABLE);
        $content = $this->current($path);
        if ($content === null) {
            throw new Problem("File does not exist: $path");
        }
        return ['path' => $path, 'content' => $content, 'sha256' => hash('sha256', $content)];
    }

    public function configureSite(?string $template = null, string $articleDirectory = '', array $editableFiles = [],
        ?string $imagesDirectory = null): array
    {
        $config = $this->validateSiteConfiguration($template, $articleDirectory, $editableFiles, $imagesDirectory);
        return $this->locked(function () use ($config) {
            $this->save('site', $config);
            return $this->safeSiteConfiguration($config);
        });
    }

    public function siteConfiguration(): array
    {
        $config = $this->load('site') ?? ['articleDirectory' => '', 'editableFiles' => [], 'template' => null];
        return $config + ['imagesDirectory' => null];
    }

    public function validateSiteConfiguration(?string $template, string $articleDirectory, array $editableFiles,
        ?string $imagesDirectory): array
    {
        if ($template !== null) {
            $this->validateContent('template.html', $template);
            if (substr_count($template, '{{title}}') < 1 || substr_count($template, '{{content}}') !== 1
                || !preg_match(self::HEAD_OPENING, $template) || preg_match('/<base[\s\/>]/i', $template)) {
                throw new Problem('Supply an HTML template beginning with an explicit head after the optional doctype, comments and html tag. Include {{title}} and exactly one {{content}}, with no base element.');
            }
        }
        if (!array_is_list($editableFiles) || count($editableFiles) > self::MAX_REPLACEMENTS) {
            throw new Problem('Supply up to ' . self::MAX_REPLACEMENTS . ' explicit existing editable paths.');
        }
        if ($articleDirectory !== '') {
            $this->sitePath($articleDirectory, true);
        }
        foreach ($editableFiles as $path) {
            $this->requireExtension($path, self::EDITABLE, write: true);
            $this->readFile($path);
        }
        if ($imagesDirectory !== null) {
            if ($imagesDirectory === '') {
                throw new Problem('Use a non-empty relative images directory or clear it.');
            }
            $absolute = $this->sitePath($imagesDirectory, true);
            if (stat($absolute)['dev'] !== stat($this->state)['dev']) {
                throw new Problem('The images directory must share the private state filesystem.');
            }
        }
        return compact('articleDirectory', 'editableFiles', 'template', 'imagesDirectory');
    }

    private function safeSiteConfiguration(array $config): array
    {
        return ['articleDirectory' => $config['articleDirectory'], 'editableFiles' => $config['editableFiles'],
            'imagesDirectory' => $config['imagesDirectory'] ?? null, 'hasTemplate' => $config['template'] !== null];
    }

    public function createPreview(string $articlePath, ?string $title = null, ?string $markdown = null, ?string $html = null): array
    {
        return $this->locked(fn () => $this->stage(bin2hex(random_bytes(16)), $articlePath, $title, $markdown, $html));
    }

    public function editArticle(string $articlePath): array
    {
        return $this->locked(function () use ($articlePath) {
            $config = $this->load('site') ?? throw new Problem('Configure the site before editing.');
            $this->requireArticle($articlePath, $config);
            $original = $this->current($articlePath) ?? throw new Problem('Article does not exist.');
            if ($this->document !== null) {
                $this->document->prepare($articlePath, $original, $original);
            } else {
                ArticleEditing::validate($original);
            }
            $id = bin2hex(random_bytes(16));
            $draft = ['articlePath' => $articlePath, 'operation' => 'edit',
                'originalSha256' => hash('sha256', $original),
                'files' => [['path' => $articlePath, 'before' => $original, 'after' => $original,
                    'mode' => fileperms($this->sitePath($articlePath)) & 0666]], 'images' => [],
                'setup' => $this->setupHash($config), 'nonce' => bin2hex(random_bytes(16)), 'expires' => time() + 86400];
            $this->save("draft-$id", $draft);
            return ['id' => $id, 'operation' => 'edit', 'articlePath' => $articlePath,
                'revision' => $this->revision($draft), 'originalSha256' => $draft['originalSha256'],
                'content' => $original, 'expiresAt' => gmdate(DATE_ATOM, $draft['expires'])];
        });
    }

    private function requireArticle(string $path, array $config): void
    {
        $this->requireExtension($path, ['html', 'htm'], write: true);
        $prefix = $config['articleDirectory'];
        if ($prefix !== '' && !str_starts_with($path, $prefix . '/')) {
            throw new Problem('The article path must be inside the configured article directory.');
        }
        if ($this->osj !== null) {
            $this->osj->validateArticlePath($path);
        } elseif ($prefix === '' && !in_array($path, $config['editableFiles'], true)) {
            throw new Problem('Editing needs a configured article directory or an explicitly allowed article.');
        }
    }

    public function updatePreview(string $id, ?string $title = null, ?string $markdown = null, ?string $html = null,
        array $patches = [], array $metadata = [], ?array $featuredImage = null, bool $removeFeaturedImage = false): array
    {
        $this->requireId($id);
        return $this->locked(function () use ($id, $title, $markdown, $html, $patches, $metadata, $featuredImage, $removeFeaturedImage) {
            $draft = $this->draft($id);
            if (($draft['operation'] ?? 'create') !== 'edit') {
                if ($patches !== [] || $metadata !== [] || $featuredImage !== null || $removeFeaturedImage) {
                    throw new Problem('Targeted changes require an edit_article preview.');
                }
                return $this->stage($id, $draft['articlePath'], $title, $markdown, $html);
            }
            $config = $this->load('site') ?? throw new Problem('Configure the site before editing.');
            $this->requireArticle($draft['articlePath'], $config);
            if ($draft['setup'] !== $this->setupHash($config)) {
                throw new Problem('Site setup changed. Reopen the article for editing.');
            }
            $original = $draft['files'][0]['before'];
            $current = $draft['files'][0]['after'];
            if ($this->document !== null) {
                if ($html === null || $title !== null || $markdown !== null || $patches !== []
                    || $metadata !== [] || $featuredImage !== null || $removeFeaturedImage) {
                    throw new Problem('Supply only the complete managed document in html.');
                }
                $html = $this->document->prepare($draft['articlePath'], $html, $original);
            } elseif ($markdown !== null || $title !== null) {
                if ($markdown !== null && (strlen($markdown) > $this->maxFileBytes || !preg_match('//u', $markdown))) {
                    throw new Problem('Use bounded UTF-8 Markdown.');
                }
                if ($html !== null || $patches !== [] || $metadata !== [] || $featuredImage !== null || $removeFeaturedImage
                    || $title === null || $markdown === null) {
                    throw new Problem('Supply exactly one mode: html, title plus markdown, or targeted changes.');
                }
                $converter = new CommonMarkConverter(['html_input' => 'strip', 'allow_unsafe_links' => false,
                    'max_nesting_level' => 30, 'max_delimiters_per_line' => 1000]);
                $html = ArticleEditing::body($current, (string) $converter->convert($markdown));
                $html = ArticleEditing::metadata($html, ['title' => $title]);
            } elseif ($html !== null) {
                if ($patches !== [] || $metadata !== [] || $featuredImage !== null || $removeFeaturedImage) {
                    throw new Problem('Supply exactly one mode: html, title plus markdown, or targeted changes.');
                }
            } else {
                $html = ArticleEditing::patch($current, $patches);
                if ($metadata !== []) {
                    $html = ArticleEditing::metadata($html, $metadata);
                }
                if ($featuredImage !== null || $removeFeaturedImage) {
                    if ($this->osj === null || ($featuredImage !== null && $removeFeaturedImage)) {
                        throw new Problem('Featured images require OSJ and exactly one add/replace or remove operation.');
                    }
                    $image = null;
                    if ($featuredImage !== null) {
                        foreach ($draft['images'] ?? [] as $candidate) {
                            if ($candidate['imageId'] === ($featuredImage['imageId'] ?? null)) {
                                $image = $candidate;
                            }
                        }
                        if ($image === null || !is_string($featuredImage['alt'] ?? null)) {
                            throw new Problem('Featured image needs a staged imageId and alt text.');
                        }
                    }
                    $html = ArticleEditing::featured($html, $image, $featuredImage['alt'] ?? '', $this->osj->siteOrigin());
                }
            }
            $this->validateContent($draft['articlePath'], $html);
            if ($this->document === null) {
                ArticleEditing::validate($html);
                ArticleEditing::preserveIdentity($original, $html);
                $html = $html === $original ? $html : ArticleEditing::modified($html);
            }
            $this->checkLimits(0, strlen($original) + strlen($html));
            $draft['files'][0]['after'] = $html;
            $draft['nonce'] = bin2hex(random_bytes(16));
            $this->save("draft-$id", $draft);
            return ['id' => $id, 'operation' => 'edit', 'articlePath' => $draft['articlePath'],
                'revision' => $this->revision($draft), 'content' => $html,
                'expiresAt' => gmdate(DATE_ATOM, $draft['expires'])];
        });
    }

    public function preview(string $id): array
    {
        $this->requireId($id);
        $draft = $this->draft($id);
        return $draft + ['revision' => $this->revision($draft)];
    }

    public function stageImage(string $draftId, array $image, array $source = [], ?string $replaceImageId = null): array
    {
        $this->requireId($draftId);
        if ($replaceImageId !== null) {
            $this->requireImageId($replaceImageId);
        }
        return $this->locked(function () use ($draftId, $image, $source, $replaceImageId): array {
            $draft = $this->draft($draftId);
            $config = $this->load('site') ?? throw new Problem('Configure the site before staging images.');
            if (($draft['setup'] ?? null) !== $this->setupHash($config)) {
                throw new Problem('Site setup changed. Update the preview before staging images.');
            }
            $directory = $config['imagesDirectory'] ?? null;
            if (!is_string($directory) || $directory === '') {
                throw new Problem('Configure an images directory with the local administrator command first.');
            }
            $bytes = $image['bytes'] ?? null;
            $mime = $image['mime'] ?? null;
            $extension = $image['extension'] ?? null;
            $width = $image['width'] ?? null;
            $height = $image['height'] ?? null;
            $sha256 = $image['sha256'] ?? null;
            if (!is_string($bytes) || $bytes === '' || strlen($bytes) > $this->maxImageBytes
                || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)
                || !in_array($extension, ['jpg', 'png', 'webp'], true)
                || !is_int($width) || $width < 1 || !is_int($height) || $height < 1
                || !is_string($sha256) || !hash_equals(hash('sha256', $bytes), $sha256)
                || ($image['size'] ?? null) !== strlen($bytes)) {
                throw new Problem('Image must be safely normalized before private staging.');
            }
            foreach ($source as $key => $value) {
                if (!in_array($key, ['fileId', 'fileName', 'declaredMime'], true) || !is_string($value) || strlen($value) > 512) {
                    throw new Problem('Invalid bounded image source metadata.');
                }
            }
            $images = $draft['images'] ?? [];
            if (!is_array($images) || !array_is_list($images)) {
                throw new Problem('Invalid private staged image state.');
            }
            $replaceIndex = null;
            if ($replaceImageId !== null) {
                foreach ($images as $index => $existing) {
                    if (($existing['imageId'] ?? null) === $replaceImageId) {
                        $replaceIndex = $index;
                        break;
                    }
                }
                if ($replaceIndex === null) {
                    throw new Problem('Staged image to replace was not found in this preview.');
                }
                if (($images[$replaceIndex]['extension'] ?? null) !== $extension) {
                    throw new Problem('Replacement image format must match the staged image format; remove and add it to change format.');
                }
            } elseif (count($images) >= $this->maxImagesPerDraft) {
                throw new Problem("A preview may stage at most $this->maxImagesPerDraft images.");
            }
            $imageId = $replaceImageId ?? bin2hex(random_bytes(16));
            $path = $replaceIndex === null ? "$directory/$imageId.$extension" : $images[$replaceIndex]['path'];
            $this->requireAvailableImageDestination($path);
            $directoryIdentity = $this->directoryIdentity($this->sitePath($directory, true))
                ?? throw new Problem('Could not identify the configured images directory.');
            foreach ($images as $index => $existing) {
                if ($index !== $replaceIndex && strcasecmp($existing['path'], $path) === 0) {
                    throw new Problem('The server-selected image destination collides with staged state.');
                }
            }
            $blob = "image-$draftId-$imageId-$sha256.bin";
            $blobPath = "$this->state/$blob";
            $createdBlob = false;
            if (is_file($blobPath)) {
                $existingBlob = @file_get_contents($blobPath);
                if (!is_string($existingBlob) || !hash_equals($sha256, hash('sha256', $existingBlob))) {
                    throw new Problem('Private staged image destination changed unexpectedly.');
                }
            } else {
                $this->replace($blobPath, $bytes, 0600, create: true);
                $createdBlob = true;
            }
            $metadata = ['imageId' => $imageId, 'path' => $path, 'mime' => $mime, 'extension' => $extension,
                'width' => $width, 'height' => $height, 'size' => strlen($bytes), 'sha256' => $sha256,
                'blob' => $blob, 'directoryIdentity' => $directoryIdentity, 'source' => $source];
            $oldBlob = null;
            if ($replaceIndex === null) {
                $images[] = $metadata;
            } else {
                $oldBlob = $images[$replaceIndex]['blob'] ?? null;
                $images[$replaceIndex] = $metadata;
            }
            $draft['images'] = $images;
            $draft['nonce'] = bin2hex(random_bytes(16));
            try {
                $this->save("draft-$draftId", $draft);
            } catch (\Throwable $error) {
                if ($createdBlob) {
                    @unlink($blobPath);
                }
                throw $error;
            }
            if (is_string($oldBlob) && $oldBlob !== $blob && preg_match('/^image-[a-f0-9-]+\.bin$/D', $oldBlob)) {
                @unlink("$this->state/$oldBlob");
            }
            return $this->imageResult($draftId, $draft, $metadata);
        });
    }

    public function listImages(string $draftId): array
    {
        $this->requireId($draftId);
        $draft = $this->draft($draftId);
        return ['id' => $draftId, 'revision' => $this->revision($draft), 'images' => array_map(
            fn (array $image): array => $this->publicImage($image), $draft['images'] ?? [])];
    }

    public function removeImage(string $draftId, string $imageId): array
    {
        $this->requireId($draftId);
        $this->requireImageId($imageId);
        return $this->locked(function () use ($draftId, $imageId): array {
            $draft = $this->draft($draftId);
            $images = $draft['images'] ?? [];
            $removed = null;
            foreach ($images as $index => $image) {
                if (($image['imageId'] ?? null) === $imageId) {
                    $removed = $image;
                    array_splice($images, $index, 1);
                    break;
                }
            }
            if ($removed === null) {
                throw new Problem('Staged image was not found in this preview.');
            }
            $draft['images'] = $images;
            $draft['nonce'] = bin2hex(random_bytes(16));
            $this->save("draft-$draftId", $draft);
            if (is_string($removed['blob'] ?? null)) {
                @unlink("$this->state/{$removed['blob']}");
            }
            return ['id' => $draftId, 'revision' => $this->revision($draft),
                'images' => array_map(fn (array $image): array => $this->publicImage($image), $images)];
        });
    }

    public function imageAsset(string $draftId, string $imageId): array
    {
        $this->requireId($draftId);
        $this->requireImageId($imageId);
        $draft = $this->draft($draftId);
        foreach ($draft['images'] ?? [] as $image) {
            if (($image['imageId'] ?? null) !== $imageId) {
                continue;
            }
            $blob = $image['blob'] ?? '';
            if (!is_string($blob) || preg_match('/^image-[a-f0-9-]+\.bin$/D', $blob) !== 1) {
                break;
            }
            $bytes = @file_get_contents("$this->state/$blob");
            $blobStat = @lstat("$this->state/$blob");
            if (!is_array($blobStat) || ($blobStat['mode'] & 0170000) !== 0100000 || $blobStat['nlink'] !== 1
                || !is_string($bytes) || strlen($bytes) !== $image['size']
                || !hash_equals($image['sha256'], hash('sha256', $bytes))) {
                throw new Problem('Staged image bytes changed.');
            }
            return $this->publicImage($image) + ['bytes' => $bytes];
        }
        throw new Problem('Staged image was not found in this preview.');
    }

    public function requestPublication(string $id, string $revision, array $imageIds = [], array $replacements = []): array
    {
        $this->requireId($id);
        if (!array_is_list($imageIds)) {
            throw new Problem('Supply selected staged image IDs as a list.');
        }
        return $this->locked(function () use ($id, $revision, $imageIds, $replacements) {
            $draft = $this->draft($id);
            if (!hash_equals($this->revision($draft), $revision)) {
                throw new Problem('The requested revision is stale. Review the latest preview and request publication again.');
            }
            $config = $this->load('site');
            if ($draft['setup'] !== $this->setupHash($config)) {
                throw new Problem('Site setup changed. Update the preview and review the new revision.');
            }
            if (count($draft['files']) !== 1) {
                throw new Problem('This preview predates the article-only workflow. Update the preview and review its new revision.');
            }
            if (!array_is_list($replacements)) {
                throw new Problem('Supply explicit file replacements as a list.');
            }
            if ($this->document !== null && $replacements !== []) {
                throw new Problem('Managed articles do not accept manual file replacements.');
            }
            $editableFiles = $config['editableFiles'] ?? [];
            $newTagIndexes = [];
            $automaticNewPages = [];
            $automaticDeletedPages = [];
            $editing = ($draft['operation'] ?? 'create') === 'edit';
            if ($editing) {
                $this->requireArticle($draft['articlePath'], $config);
                $current = $this->current($draft['articlePath']);
                if ($current === null || !hash_equals($draft['originalSha256'], hash('sha256', $current))) {
                    throw new Problem('Published article changed. Reopen it for editing; this edit is stale.');
                }
                if ($draft['files'][0]['after'] === $draft['files'][0]['before']) {
                    throw new Problem('The edit contains no changes.');
                }
            }
            if ($this->osj !== null) {
                if ($replacements !== []) {
                    throw new Problem('OSJ manages all listing replacements automatically; omit manual replacements.');
                }
                $plan = $editing
                    ? $this->osj->planEdit($draft['articlePath'], $draft['files'][0]['before'], $draft['files'][0]['after'], $config['editableFiles'])
                    : $this->osj->plan($draft['articlePath'], $draft['files'][0]['after']);
                // Only the trusted OSJ planner may derive tag indexes for this one review.
                if ($this->tagTemplate !== null) {
                    foreach ($plan['tagArchives'] as $base) {
                        if (!preg_match('~^tag/[a-z0-9]+(?:-[a-z0-9]+)*$~D', $base)) {
                            throw new Problem('Invalid OSJ tag archive path.');
                        }
                        $editableFiles[] = $base . '/index.html';
                        if (in_array($base, $plan['newTagArchives'], true)) {
                            $newTagIndexes[$base . '/index.html'] = true;
                        }
                    }
                }
                $replacements = $plan['replacements'];
                $automaticNewPages = $plan['newFiles'];
                $automaticDeletedPages = $plan['deletedFiles'] ?? [];
            }
            $files = [];
            $textBytes = strlen($draft['files'][0]['after']) + strlen($draft['files'][0]['before'] ?? '');
            $approvalBytes = $textBytes;
            $seen = [strtolower($draft['articlePath']) => true];
            $this->checkLimits(count($replacements), $textBytes);
            $this->checkApprovalBytes($approvalBytes);
            $imagesById = [];
            foreach ($draft['images'] ?? [] as $image) {
                $imagesById[$image['imageId']] = $image;
            }
            foreach ($imageIds as $imageId) {
                if (!is_string($imageId) || preg_match('/^[a-f0-9]{32}$/D', $imageId) !== 1
                    || !isset($imagesById[$imageId])) {
                    throw new Problem('Selected staged image was not found in this preview.');
                }
                $image = $imagesById[$imageId];
                $key = strtolower($image['path']);
                if (isset($seen[$key])) {
                    throw new Problem("Duplicate publication path: {$image['path']}");
                }
                $seen[$key] = true;
                $asset = $this->imageAsset($id, $imageId);
                $this->requireAvailableImageDestination($image['path']);
                if (($image['directoryIdentity'] ?? null) !== $this->directoryIdentity(
                    $this->sitePath(dirname($image['path']), true))) {
                    throw new Problem('Configured images directory changed after staging.');
                }
                $approvalBytes += strlen($asset['bytes']);
                $this->checkApprovalBytes($approvalBytes);
                $files[] = ['kind' => 'image', 'imageId' => $imageId, 'path' => $image['path'],
                    'before' => null, 'after' => $asset['bytes'], 'mode' => 0644, 'mime' => $image['mime'],
                    'width' => $image['width'], 'height' => $image['height'],
                    'directoryIdentity' => $image['directoryIdentity']];
            }
            foreach ($draft['images'] ?? [] as $stagedImage) {
                if (str_contains($draft['files'][0]['after'], '/' . $stagedImage['path'])
                    && !in_array($stagedImage['imageId'], $imageIds, true)) {
                    throw new Problem('Select every staged image referenced by the article in imageIds.');
                }
            }
            if ($this->document !== null) {
                $path = $draft['articlePath'];
                $after = $this->document->imagePaths($path, $draft['files'][0]['after']);
                $before = $editing ? $this->document->imagePaths($path, $draft['files'][0]['before']) : [];
                $staged = array_column($files, 'path');
                foreach ($after as $assetPath) {
                    if (in_array($assetPath, $staged, true)) {
                        continue;
                    }
                    if (!in_array($assetPath, $before, true)
                        || !str_starts_with($assetPath, ($config['imagesDirectory'] ?? '') . '/')
                        || $this->currentBinary($assetPath) === null) {
                        throw new Problem('Use an image staged for this draft or retained from this article.');
                    }
                }
                if (array_diff($staged, $after) !== []) {
                    throw new Problem('Select only images used by the managed article.');
                }
            }
            $files[] = $draft['files'][0] + ['kind' => 'text'];
            foreach ($replacements as $replacement) {
                if ($replacement instanceof \stdClass) {
                    $replacement = get_object_vars($replacement);
                }
                if (!is_array($replacement) || !is_string($replacement['path'] ?? null)
                    || !is_string($replacement['content'] ?? null) || !is_string($replacement['expectedSha256'] ?? null)) {
                    throw new Problem('Each replacement needs path, content and expectedSha256 from read_file.');
                }
                $path = $replacement['path'];
                $key = strtolower($path);
                $editable = in_array($path, $editableFiles, true)
                    || ($this->managePagination && OsjPublishing::paginationAllowed($path, $editableFiles));
                if (isset($seen[$key]) || !$editable) {
                    throw new Problem("Duplicate or unconfigured replacement path: $path");
                }
                $seen[$key] = true;
                $before = $this->readFile($path);
                if (!hash_equals($before['sha256'], $replacement['expectedSha256'])) {
                    throw new Problem("File changed since inspection. Read it again: $path");
                }
                $this->validateContent($path, $replacement['content']);
                $replacementBytes = strlen($before['content']) + strlen($replacement['content']);
                $textBytes += $replacementBytes;
                $approvalBytes += $replacementBytes;
                $this->checkLimits(count($replacements), $textBytes);
                $this->checkApprovalBytes($approvalBytes);
                $files[] = ['kind' => 'text', 'path' => $path, 'before' => $before['content'], 'after' => $replacement['content'],
                    'mode' => fileperms($this->sitePath($path)) & 0666];
            }
            foreach ($automaticNewPages as $path => $content) {
                if (!is_string($path) || !is_string($content)
                    || (!isset($newTagIndexes[$path]) && !OsjPublishing::paginationAllowed($path, $editableFiles))) {
                    throw new Problem('Invalid automatically generated OSJ archive path.');
                }
                $this->requireExtension($path, ['html'], write: true);
                $key = strtolower($path);
                if (isset($seen[$key]) || $this->current($path, allowMissingParents: true) !== null) {
                    throw new Problem("Generated archive file already exists: $path");
                }
                $seen[$key] = true;
                $this->validateContent($path, $content);
                $textBytes += strlen($content);
                $approvalBytes += strlen($content);
                $this->checkLimits(count($replacements) + count($automaticNewPages), $textBytes);
                $this->checkApprovalBytes($approvalBytes);
                $files[] = ['kind' => 'text', 'path' => $path, 'before' => null,
                    'after' => $content, 'mode' => 0644];
            }
            foreach ($automaticDeletedPages as $path) {
                if (!OsjPublishing::paginationAllowed($path, $editableFiles)
                    || (!$this->managePagination && !in_array($path, $editableFiles, true))
                    || isset($seen[strtolower($path)])) {
                    throw new Problem('Unconfigured or invalid archive deletion path.');
                }
                $seen[strtolower($path)] = true;
                $before = $this->readFile($path)['content'];
                $textBytes += strlen($before);
                $approvalBytes += strlen($before);
                $this->checkLimits(count($replacements) + count($automaticNewPages) + count($automaticDeletedPages), $textBytes);
                $this->checkApprovalBytes($approvalBytes);
                $files[] = ['kind' => 'text', 'path' => $path, 'before' => $before, 'after' => null,
                    'mode' => fileperms($this->sitePath($path)) & 0666];
            }
            [$manifestFiles, $blobs] = $this->freezeFiles($files);
            $manifest = ['type' => 'publication', 'publicationId' => $id, 'draftId' => $id,
                'revision' => $revision, 'setup' => $draft['setup'], 'files' => $manifestFiles];
            if ($editing) {
                $manifest['articleOperation'] = 'edit';
            }
            if ($editing || $this->document !== null) {
                $manifest['articlePath'] = $draft['articlePath'];
            }
            $manifest['digest'] = hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR));
            $request = $this->approvals->createRequest($manifest, $blobs);
            return $this->requestResult($request);
        });
    }

    public function requestRollback(string $publicationId): array
    {
        $this->requireId($publicationId);
        return $this->locked(function () use ($publicationId) {
            $record = $this->load("publication-$publicationId");
            if (($record['status'] ?? null) !== 'published') {
                throw new Problem('No active publication for this ID.');
            }
            $recordFiles = $this->hydrateStoredFiles($record['files']);
            $files = array_map(fn ($file) => array_diff_key($file, ['before' => true, 'after' => true]) + [
                'before' => $file['after'], 'after' => $file['before'],
            ], array_reverse($recordFiles));
            $approvalBytes = 0;
            foreach ($files as $file) {
                if ($this->currentFile($file, allowMissingParents: true) !== $file['before']) {
                    throw new Problem("Published file changed; rollback is unsafe: {$file['path']}");
                }
                $approvalBytes += ($file['before'] === null ? 0 : strlen($file['before']))
                    + ($file['after'] === null ? 0 : strlen($file['after']));
                $this->checkApprovalBytes($approvalBytes);
            }
            [$manifestFiles, $blobs] = $this->freezeFiles($files);
            $manifest = ['type' => 'rollback', 'publicationId' => $publicationId,
                'directories' => $record['directories'] ?? [], 'files' => $manifestFiles];
            $manifest['digest'] = hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR));
            $request = $this->approvals->createRequest($manifest, $blobs);
            return $this->requestResult($request);
        });
    }

    public function requestStatus(string $requestId): array
    {
        $request = $this->approvals->request($requestId);
        $status = $request['status'] === 'executing' ? 'pending' : $request['status'];
        $verified = [];
        if ($this->document !== null && $status === 'published' && isset($request['manifest']['articlePath'])) {
            $path = $request['manifest']['articlePath'];
            foreach ($request['manifest']['files'] as $file) {
                if ($file['path'] !== $path) {
                    continue;
                }
                $content = $this->current($path, allowMissingParents: true);
                $verified = ['articlePath' => $path, 'articleSha256' => $file['afterHash'],
                    'matchesCurrentArticle' => $content !== null && hash_equals($file['afterHash'], hash('sha256', $content))];
                break;
            }
        }
        return ['requestId' => $requestId, 'type' => $request['manifest']['type'], 'status' => $status,
            'createdAt' => gmdate(DATE_ATOM, $request['created_at']), 'expiresAt' => gmdate(DATE_ATOM, $request['expires_at'])]
            + (isset($request['publicationId']) ? ['publicationId' => $request['publicationId']] : [])
            + (isset($request['error']) ? ['error' => $request['error']] : []) + $verified;
    }

    public function requestReview(string $requestId, string $peer): array
    {
        $request = $this->approvals->request($requestId);
        $status = $request['status'] === 'executing' ? 'pending' : $request['status'];
        $manifest = $request['manifest'];
        $review = ['status' => $status, 'publicationId' => $manifest['publicationId']];
        if ($status !== 'pending') {
            return $review;
        }
        $review['session'] = $this->approvals->createSession($requestId, $peer);
        if ($review['session'] === null) {
            return $review;
        }

        $files = [];
        foreach ($manifest['files'] as $entry) {
            $file = $entry;
            foreach (['before', 'after'] as $side) {
                $file[$side] = ($entry['kind'] ?? 'text') === 'image' ? null
                    : ($entry[$side . 'Blob'] === null ? null : $this->approvals->blob($requestId, $entry[$side . 'Blob']));
            }
            $files[] = $file;
        }
        return $review + ['requestId' => $requestId, 'type' => $manifest['type'],
            'digest' => $manifest['digest'], 'createdAt' => gmdate(DATE_ATOM, $request['created_at']),
            'expiresAt' => gmdate(DATE_ATOM, $request['expires_at']),
            'files' => $files, 'articleOperation' => $manifest['articleOperation'] ?? 'create',
            'articlePath' => $manifest['articlePath'] ?? null]
            + (isset($manifest['draftId']) ? ['draftId' => $manifest['draftId']] : []);
    }

    public function frozenArticle(string $requestId): array
    {
        if ($this->document === null) {
            throw new Problem('No managed publication document is configured.');
        }
        $request = $this->approvals->request($requestId);
        $manifest = $request['manifest'];
        if (!in_array($request['status'], ['pending', 'executing'], true)
            || $manifest['type'] !== 'publication' || !is_string($manifest['articlePath'] ?? null)) {
            throw new Problem('Frozen article is no longer available.');
        }
        $images = [];
        $content = null;
        foreach ($manifest['files'] as $index => $file) {
            if ($file['path'] === $manifest['articlePath']) {
                $content = $this->requestText($requestId, $index, 'after');
            } elseif ($file['kind'] === 'image') {
                $images[] = $file;
            }
        }
        if ($content === null) {
            throw new Problem('Frozen article is missing.');
        }
        return ['path' => $manifest['articlePath'], 'content' => $content, 'images' => $images];
    }

    public function requestAsset(string $requestId, string $imageId): array
    {
        $this->requireImageId($imageId);
        $request = $this->approvals->request($requestId);
        if (!in_array($request['status'], ['pending', 'executing'], true)) {
            throw new Problem('Frozen review image is no longer available.');
        }
        foreach ($request['manifest']['files'] as $entry) {
            if (($entry['kind'] ?? 'text') !== 'image' || ($entry['imageId'] ?? null) !== $imageId) {
                continue;
            }
            $side = ($entry['afterBlob'] ?? null) === null ? 'before' : 'after';
            $blob = $entry[$side . 'Blob'] ?? null;
            if (!is_string($blob)) {
                break;
            }
            $bytes = $this->approvals->blob($requestId, $blob);
            if (strlen($bytes) !== $entry[$side . 'Size']
                || !hash_equals($entry[$side . 'Hash'], hash('sha256', $bytes))) {
                throw new Problem('Frozen review image bytes changed.');
            }
            return ['bytes' => $bytes, 'mime' => $entry['mime'], 'size' => strlen($bytes)];
        }
        throw new Problem('Frozen review image was not found.');
    }

    public function requestText(string $requestId, int $index, string $side): string
    {
        $request = $this->approvals->request($requestId);
        if (!in_array($request['status'], ['pending', 'executing'], true) || $index < 0
            || !in_array($side, ['before', 'after'], true)) {
            throw new Problem('Frozen review text is no longer available.');
        }
        $entry = $request['manifest']['files'][$index] ?? null;
        if (!is_array($entry) || ($entry['kind'] ?? 'text') !== 'text'
            || !is_string($entry[$side . 'Blob'] ?? null)) {
            throw new Problem('Frozen review text was not found.');
        }
        $content = $this->approvals->blob($requestId, $entry[$side . 'Blob']);
        if (strlen($content) !== $entry[$side . 'Size']
            || !hash_equals($entry[$side . 'Hash'], hash('sha256', $content))) {
            throw new Problem('Frozen review text bytes changed.');
        }
        return $content;
    }

    public function executeRequest(string $requestId): array
    {
        return $this->locked(function () use ($requestId) {
            $request = $this->approvals->request($requestId);
            if ($request['status'] === 'executing') {
                return $this->reconcileExecutingRequest($requestId, $request);
            }
            if ($request['status'] !== 'pending') {
                throw new Problem('Publication request is no longer pending.');
            }
            $manifest = $request['manifest'];
            if (!hash_equals($manifest['digest'] ?? '', hash('sha256', json_encode(
                array_diff_key($manifest, ['digest' => true]), JSON_THROW_ON_ERROR)))) {
                $this->approvals->transition($requestId, 'pending', 'stale', ['error' => 'Frozen request digest changed.']);
                throw new Problem('Frozen publication request is stale.');
            }
            if ($manifest['type'] === 'publication') {
                $draft = $this->draft($manifest['draftId']);
                if (!hash_equals($this->revision($draft), $manifest['revision'])
                    || $manifest['setup'] !== $this->setupHash($this->load('site'))) {
                    $this->approvals->transition($requestId, 'pending', 'stale', ['error' => 'Draft or setup changed.']);
                    throw new Problem('Frozen publication request is stale.');
                }
            }
            $files = $this->thawFiles($requestId, $manifest['files']);
            $status = $manifest['type'] === 'publication' ? 'published' : 'rolledBack';
            try {
                $this->validateFrozenFiles($files, $status, $manifest['directories'] ?? []);
            } catch (Problem $error) {
                $this->approvals->transition($requestId, 'pending', 'stale',
                    ['error' => 'Public files or destinations changed after review.']);
                throw new Problem('Frozen publication request is stale. ' . $error->getMessage());
            }
            $this->approvals->transition($requestId, 'pending', 'executing');
            try {
                $cleanupPending = $this->transact($manifest['publicationId'], $files, $status, $manifest['directories'] ?? []);
            } catch (\Throwable $error) {
                $this->approvals->transition($requestId, 'executing', 'failed', ['error' => 'Publication operation failed.']);
                throw $error;
            }
            $result = ['publicationId' => $manifest['publicationId'], 'paths' => array_column($files, 'path'),
                'cleanupPending' => $cleanupPending];
            $this->pruneDrafts();
            $this->approvals->transition($requestId, 'executing', 'published', $result);
            return $result;
        }, recover: true);
    }

    private function reconcileExecutingRequest(string $requestId, array $request): array
    {
        $manifest = $request['manifest'];
        $record = $this->load('publication-' . $manifest['publicationId']);
        $expected = $manifest['type'] === 'publication' ? 'published' : 'rolledBack';
        if (($record['status'] ?? null) === $expected) {
            $result = ['publicationId' => $manifest['publicationId'], 'paths' => array_column($manifest['files'], 'path'),
                'cleanupPending' => false];
            $this->approvals->transition($requestId, 'executing', 'published', $result);
            return $result;
        }
        $this->approvals->transition($requestId, 'executing', 'failed',
            ['error' => 'Approved operation stopped before it committed. Recovery restored previous files.']);
        throw new Problem('Approved publication failed before commit; previous files were restored.');
    }

    private function requestResult(array $request): array
    {
        $manifest = $request['manifest'];
        return ['requestId' => $request['id'], 'status' => 'pending', 'published' => false,
            'expiresAt' => gmdate(DATE_ATOM, $request['expires_at']), 'digest' => $manifest['digest'],
            'paths' => array_column($manifest['files'], 'path')];
    }

    private function freezeFiles(array $files): array
    {
        $manifest = [];
        $blobs = [];
        foreach ($files as $file) {
            $entry = ['kind' => $file['kind'] ?? 'text', 'path' => $file['path'], 'mode' => $file['mode'],
                'operation' => $file['before'] === null ? 'created' : ($file['after'] === null ? 'deleted' : 'updated')];
            foreach (['imageId', 'mime', 'width', 'height', 'directoryIdentity'] as $field) {
                if (isset($file[$field])) {
                    $entry[$field] = $file[$field];
                }
            }
            foreach (['before', 'after'] as $side) {
                $content = $file[$side];
                $entry[$side . 'Hash'] = $content === null ? null : hash('sha256', $content);
                $entry[$side . 'Size'] = $content === null ? 0 : strlen($content);
                $entry[$side . 'Blob'] = null;
                if ($content !== null) {
                    $blob = bin2hex(random_bytes(16));
                    $entry[$side . 'Blob'] = $blob;
                    $blobs[$blob] = $content;
                }
            }
            $manifest[] = $entry;
        }
        return [$manifest, $blobs];
    }

    private function thawFiles(string $requestId, array $entries): array
    {
        $files = [];
        foreach ($entries as $entry) {
            $file = array_intersect_key($entry, array_flip(
                ['kind', 'path', 'mode', 'imageId', 'mime', 'width', 'height', 'directoryIdentity']));
            foreach (['before', 'after'] as $side) {
                $content = $entry[$side . 'Blob'] === null ? null : $this->approvals->blob($requestId, $entry[$side . 'Blob']);
                if (($content === null ? null : hash('sha256', $content)) !== $entry[$side . 'Hash']
                    || ($content === null ? 0 : strlen($content)) !== $entry[$side . 'Size']) {
                    throw new Problem('Frozen publication bytes changed.');
                }
                $file[$side] = $content;
            }
            $files[] = $file;
        }
        return $files;
    }

    private function stage(string $id, string $articlePath, ?string $title, ?string $markdown, ?string $html): array
    {
        $config = $this->load('site') ?? throw new Problem('Configure the site before staging a preview.');
        $prefix = $config['articleDirectory'];
        $this->requireExtension($articlePath, ['html', 'htm'], write: true);
        if ($prefix !== '' && !str_starts_with($articlePath, $prefix . '/')) {
            throw new Problem('The article path must be inside the configured article directory.');
        }
        if ($this->current($articlePath, allowMissingParents: true) !== null) {
            throw new Problem("The article already exists: $articlePath");
        }
        if ($this->document !== null) {
            if ($html === null || $title !== null || $markdown !== null) {
                throw new Problem('Supply only the complete managed document in html.');
            }
            $html = $this->document->prepare($articlePath, $html, null);
        } elseif ($html === null) {
            if ($title === null || $markdown === null) {
                throw new Problem('Supply either complete html or both title and markdown.');
            }
            if ($config['template'] === null && $this->osj === null) {
                throw new Problem('Configure an HTML template before staging Markdown.');
            }
            if (trim($title) === '' || strlen($title) > 300 || strlen($markdown) > $this->maxFileBytes
                || !preg_match('//u', $title) || !preg_match('//u', $markdown)) {
                throw new Problem("Use a non-empty UTF-8 title up to 300 bytes and UTF-8 Markdown up to $this->maxFileBytes bytes.");
            }
            $converter = new CommonMarkConverter(['html_input' => 'strip', 'allow_unsafe_links' => false, 'max_nesting_level' => 30, 'max_delimiters_per_line' => 1000]);
            $body = (string) $converter->convert($markdown);
            $html = $this->osj !== null
                ? $this->osj->render($articlePath, $title, $body)
                : strtr($config['template'], [
                    '{{title}}' => htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                    '{{content}}' => $body,
                ]);
        } elseif ($title !== null || $markdown !== null) {
            throw new Problem('Supply either complete html or both title and markdown.');
        }

        $this->validateContent($articlePath, $html);
        if (!preg_match(self::HEAD_OPENING, $html)) {
            throw new Problem('Article HTML needs an explicit head for the preview.');
        }
        $this->checkLimits(0, strlen($html));
        $files = [['path' => $articlePath, 'before' => null, 'after' => $html, 'mode' => 0644]];
        $existingDraft = $this->load("draft-$id");
        $existingImages = $existingDraft['images'] ?? [];
        if ($existingImages !== [] && ($existingDraft['setup'] ?? null) !== $this->setupHash($config)) {
            throw new Problem('Remove staged images before updating a preview after site setup changed.');
        }
        $draft = ['articlePath' => $articlePath, 'files' => $files, 'images' => $existingImages,
            'setup' => $this->setupHash($config),
            'nonce' => bin2hex(random_bytes(16)), 'expires' => time() + 86400];
        $this->save("draft-$id", $draft);
        return ['id' => $id, 'revision' => $this->revision($draft), 'articlePath' => $articlePath,
            'expiresAt' => gmdate(DATE_ATOM, $draft['expires']), 'paths' => array_column($files, 'path')];
    }

    private function checkLimits(int $replacements, int $bytes): void
    {
        if ($replacements > $this->maxReplacements) {
            throw new Problem("Supply at most $this->maxReplacements explicit file replacements.");
        }
        if ($bytes > $this->maxPublicationBytes) {
            throw new Problem("Publication exceeds $this->maxPublicationBytes bytes including original file snapshots.");
        }
    }

    private function checkApprovalBytes(int $bytes): void
    {
        if ($bytes > $this->maxApprovalBytes) {
            throw new Problem("Approval package exceeds $this->maxApprovalBytes bytes.");
        }
    }

    /** Returns true if the file changes committed and journal cleanup still needs a retry. */
    private function transact(string $id, array $files, string $status, array $directories = []): bool
    {
        $publishing = $status === 'published';
        $missing = [];
        $device = stat($this->state)['dev'];
        $this->checkDirectoryIdentities($directories);
        foreach ($files as $file) {
            $path = $file['path'];
            $creating = $publishing && $file['before'] === null;
            if (($file['kind'] ?? 'text') === 'image'
                && ($file['directoryIdentity'] ?? null) !== $this->directoryIdentity(
                    $this->sitePath(dirname($path), true))) {
                throw new Problem("Images directory changed since review: $path");
            }
            if ($creating && ($file['kind'] ?? 'text') === 'image') {
                $this->requireAvailableImageDestination($path);
            }
            if ($creating) { $this->checkNewTagDirectory($path); }
            if ($this->currentFile($file, allowMissingParents: $creating) !== $file['before']) {
                throw new Problem("File changed since staging. Refresh the proposed changes: $path");
            }
            $parent = dirname($path);
            if ($creating) {
                // The new article is the only file that may introduce directories.
                while ($parent !== '.' && !is_dir("$this->root/$parent")) {
                    array_unshift($missing, $parent);
                    $parent = dirname($parent);
                }
            }
            if (stat($parent === '.' ? $this->root : $this->sitePath($parent, true))['dev'] !== $device) {
                throw new Problem("Destination is on a different filesystem: $path");
            }
        }

        $journalFiles = $this->storeTransactionFiles($files);
        $this->save('pending', ['id' => $id, 'files' => $journalFiles, 'status' => $status, 'directories' => $directories]);
        try {
            foreach ($missing as $directory) {
                $target = $this->sitePath($directory, true, allowMissingParents: true);
                if (!@mkdir($target, 0755)) {
                    throw new Problem("Could not create article directory: $directory");
                }
                $identity = $this->directoryIdentity($target)
                    ?? throw new Problem("Could not identify new article directory: $directory");
                $directories[$directory] = $identity;
                $this->save('pending', ['id' => $id, 'files' => $journalFiles, 'status' => $status, 'directories' => $directories]);
                // Web users need traversal even when the PHP entry point uses a private umask.
                if (!@chmod($target, 0755)) {
                    throw new Problem("Could not set permissions on article directory: $directory");
                }
            }
            foreach ($files as $file) {
                $this->applyFile($file, $file['before'], $file['after']);
            }
            $this->save("publication-$id", ['files' => $journalFiles, 'status' => $status, 'directories' => $directories]);
        } catch (\Throwable $error) {
            // Include the last successful mkdir even if saving its identity was the failed operation.
            $this->recover($directories);
            $detail = $error instanceof Problem ? ' ' . $error->getMessage() : '';
            throw new Problem('Publication operation failed. Previous files were restored.' . $detail);
        }
        // For rollback, commit the restored files before removing empty directories.
        try {
            $this->recover();
            return false;
        } catch (Problem) {
            return true;
        }
    }

    private function checkNewTagDirectory(string $path): void
    {
        if ($this->tagTemplate !== null && preg_match('~^tag/[^/]+/index\.html$~D', $path)
            && file_exists($this->root . '/' . dirname($path))) {
            throw new Problem("Tag directory appeared since review: $path");
        }
    }

    private function validateFrozenFiles(array $files, string $status, array $directories): void
    {
        $publishing = $status === 'published';
        $this->checkDirectoryIdentities($directories);
        foreach ($files as $file) {
            $path = $file['path'];
            $creating = $publishing && $file['before'] === null;
            if (($file['kind'] ?? 'text') === 'image') {
                if (($file['directoryIdentity'] ?? null) !== $this->directoryIdentity(
                    $this->sitePath(dirname($path), true))) {
                    throw new Problem("Images directory changed since review: $path");
                }
                if ($creating) {
                    $this->requireAvailableImageDestination($path);
                }
            }
            if ($creating) { $this->checkNewTagDirectory($path); }
            if ($this->currentFile($file, allowMissingParents: $creating) !== $file['before']) {
                throw new Problem("File changed since review: $path");
            }
        }
    }

    private function recover(?array $directories = null): void
    {
        $pending = $this->load('pending');
        if ($pending === null) {
            return;
        }
        $directories ??= $pending['directories'] ?? [];
        $record = $this->load('publication-' . $pending['id']);
        $committed = ($record['status'] ?? null) === $pending['status'];
        if (!$committed) {
            $this->checkDirectoryIdentities($directories, allowMissing: $pending['status'] === 'published');
            $failed = [];
            foreach (array_reverse($this->hydrateStoredFiles($pending['files'])) as $file) {
                try {
                    if ($this->currentFile($file, allowMissingParents: true) !== $file['before']) {
                        $this->applyFile($file, $file['after'], $file['before']);
                    }
                } catch (\Throwable) {
                    $failed[] = $file['path'];
                }
            }
            if ($failed !== []) {
                throw new Problem('Recovery blocked by filesystem changes or permissions. Check: ' . implode(', ', $failed));
            }
        }
        if (($pending['status'] === 'published' && !$committed) || ($pending['status'] === 'rolledBack' && $committed)) {
            $this->removeEmptyDirectories($directories);
        }
        if (!@unlink($this->state . '/pending.json')) {
            throw new Problem('Could not clear the recovery journal. Check private state permissions.');
        }
    }

    private function removeEmptyDirectories(array $directories): void
    {
        foreach (array_reverse($directories, preserve_keys: true) as $directory => $identity) {
            try {
                $path = $this->sitePath((string) $directory, true, allowMissingParents: true);
            } catch (Problem) {
                continue;
            }
            if ($this->directoryIdentity($path) !== $identity || @rmdir($path)) {
                continue;
            }
            $entries = @scandir($path);
            if ($entries === false || count($entries) === 2) {
                throw new Problem("Could not remove empty article directory: $directory");
            }
        }
    }

    private function checkDirectoryIdentities(array $directories, bool $allowMissing = false): void
    {
        foreach ($directories as $directory => $identity) {
            $path = $this->sitePath((string) $directory, true, allowMissingParents: true);
            $current = $this->directoryIdentity($path);
            if ($current !== $identity && !($allowMissing && $current === null)) {
                throw new Problem("Article directory changed since publication: $directory");
            }
        }
    }

    private function directoryIdentity(string $path): ?array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        return $stat !== false && ($stat['mode'] & 0170000) === 0040000 ? [$stat['dev'], $stat['ino']] : null;
    }

    private function apply(array $file, ?string $expected, ?string $content): void
    {
        $path = $file['path'];
        $parentIdentity = $this->parentIdentity($path);
        $verifyParent = fn () => $this->verifyParentIdentity($path, $parentIdentity);
        if ($this->current($path) !== $expected) {
            throw new Problem("File changed during publication: $path");
        }
        $absolute = $this->sitePath($path);
        if ($content === null) {
            $verifyParent();
            if (!@unlink($absolute)) {
                throw new Problem("Could not remove published file: $path");
            }
            $verifyParent();
        } else {
            $this->replace($absolute, $content, $file['mode'], $expected === null, $verifyParent, $verifyParent);
        }
    }

    private function currentFile(array $file, bool $allowMissingParents = false): ?string
    {
        return ($file['kind'] ?? 'text') === 'image'
            ? $this->currentBinary($file['path'], $allowMissingParents)
            : $this->current($file['path'], $allowMissingParents);
    }

    private function applyFile(array $file, ?string $expected, ?string $content): void
    {
        if (($file['kind'] ?? 'text') !== 'image') {
            $this->apply($file, $expected, $content);
            return;
        }
        $path = $file['path'];
        $parentIdentity = $this->parentIdentity($path);
        $verifyParent = fn () => $this->verifyParentIdentity($path, $parentIdentity);
        if ($this->currentBinary($path, allowMissingParents: $expected === null) !== $expected) {
            throw new Problem("File changed during publication: $path");
        }
        $absolute = $this->sitePath($path, allowMissingParents: $expected === null);
        if ($content === null) {
            $verifyParent();
            if (!@unlink($absolute)) {
                throw new Problem("Could not remove published file: $path");
            }
            $verifyParent();
            return;
        }
        if (strlen($content) > $this->maxImageBytes) {
            throw new Problem("Published image exceeds the configured byte limit: $path");
        }
        $this->replace($absolute, $content, $file['mode'], $expected === null, $verifyParent, $verifyParent);
    }

    private function storeTransactionFiles(array $files): array
    {
        $stored = [];
        foreach ($files as $file) {
            if (($file['kind'] ?? 'text') !== 'image') {
                $stored[] = $file;
                continue;
            }
            $entry = array_diff_key($file, ['before' => true, 'after' => true]);
            foreach (['before', 'after'] as $side) {
                $content = $file[$side];
                $hash = $content === null ? null : hash('sha256', $content);
                $entry[$side . 'Hash'] = $hash;
                $entry[$side . 'Size'] = $content === null ? 0 : strlen($content);
                $entry[$side . 'Blob'] = $content === null ? null : "binary-$hash.bin";
                if ($content !== null) {
                    $path = "$this->state/{$entry[$side . 'Blob']}";
                    if (is_file($path)) {
                        $existing = @file_get_contents($path);
                        if (!is_string($existing) || !hash_equals($hash, hash('sha256', $existing))) {
                            throw new Problem('Private binary publication state changed unexpectedly.');
                        }
                    } else {
                        $this->replace($path, $content, 0600, create: true);
                    }
                }
            }
            $stored[] = $entry;
        }
        return $stored;
    }

    private function hydrateStoredFiles(array $stored): array
    {
        $files = [];
        foreach ($stored as $entry) {
            if (($entry['kind'] ?? 'text') !== 'image') {
                $files[] = $entry + ['kind' => 'text'];
                continue;
            }
            $file = array_diff_key($entry, array_flip(['beforeHash', 'beforeSize', 'beforeBlob', 'afterHash', 'afterSize', 'afterBlob']));
            foreach (['before', 'after'] as $side) {
                $blob = $entry[$side . 'Blob'] ?? null;
                if ($blob === null) {
                    $file[$side] = null;
                    continue;
                }
                $hash = $entry[$side . 'Hash'] ?? null;
                if (!is_string($hash) || !is_string($blob) || $blob !== "binary-$hash.bin"
                    || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
                    throw new Problem('Private binary publication record is invalid.');
                }
                $content = @file_get_contents("$this->state/$blob", length: $this->maxImageBytes + 1);
                if (!is_string($content) || strlen($content) !== ($entry[$side . 'Size'] ?? -1)
                    || !hash_equals($hash, hash('sha256', $content))) {
                    throw new Problem('Private binary publication bytes changed.');
                }
                $file[$side] = $content;
            }
            $files[] = $file;
        }
        return $files;
    }

    private function draft(string $id): array
    {
        $draft = $this->load("draft-$id");
        if ($draft === null || $draft['expires'] < time() || $this->load("publication-$id") !== null) {
            throw new Problem('Preview not found, expired or already published. Create a new preview.');
        }
        return $draft;
    }

    private function revision(array $draft): string
    {
        return hash('sha256', json_encode($draft, JSON_THROW_ON_ERROR));
    }

    private function setupHash(?array $config): string
    {
        $setup = $this->document === null ? $config : [$config, $this->document->identity()];
        if ($this->tagTemplate !== null) {
            $setup = [$setup, 'osj_tag_template' => $this->tagTemplate];
        }
        if ($this->managePagination) {
            $setup = [$setup, 'osj_manage_pagination'];
        }
        return hash('sha256', json_encode($setup, JSON_THROW_ON_ERROR));
    }

    private function validateContent(string $path, string $content): void
    {
        if ($content === '' || strlen($content) > $this->maxFileBytes || !preg_match('//u', $content) || str_contains($content, "\0")) {
            throw new Problem("Expected non-empty UTF-8 text up to $this->maxFileBytes bytes: $path");
        }
        $extension = $this->extension($path);
        $scan = $extension === 'xml' ? preg_replace('/^\xEF\xBB\xBF|^<\?xml\s[^?]*\?>/i', '', ltrim($content, "\xEF\xBB\xBF")) : $content;
        if (str_contains($scan, '<?') || preg_match('/<!--\s*#/', $content)) {
            throw new Problem("Server-side instructions are forbidden: $path");
        }
        if ($extension === 'json') {
            try {
                json_decode($content, flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new Problem("Invalid JSON: $path");
            }
        }
        if ($extension === 'xml' && (stripos($content, '<!DOCTYPE') !== false
            || !(@(new \DOMDocument())->loadXML($content, LIBXML_NONET)))) {
            throw new Problem("Invalid XML or forbidden DOCTYPE: $path");
        }
    }

    private function current(string $path, bool $allowMissingParents = false): ?string
    {
        $absolute = $this->sitePath($path, allowMissingParents: $allowMissingParents);
        if (!file_exists($absolute)) {
            return null;
        }
        $content = @file_get_contents($absolute, length: $this->maxFileBytes + 1);
        if ($content === false || strlen($content) > $this->maxFileBytes || !preg_match('//u', $content) || str_contains($content, "\0")) {
            throw new Problem("Expected a readable UTF-8 file up to $this->maxFileBytes bytes: $path");
        }
        return $content;
    }

    private function currentBinary(string $path, bool $allowMissingParents = false): ?string
    {
        $absolute = $this->sitePath($path, allowMissingParents: $allowMissingParents);
        if (!file_exists($absolute)) {
            return null;
        }
        $content = @file_get_contents($absolute, length: $this->maxImageBytes + 1);
        if (!is_string($content) || strlen($content) > $this->maxImageBytes) {
            throw new Problem("Expected a readable image up to $this->maxImageBytes bytes: $path");
        }
        return $content;
    }

    private function requireAvailableImageDestination(string $path): void
    {
        $absolute = $this->sitePath($path, allowMissingParents: true);
        if (file_exists($absolute)) {
            throw new Problem("Image destination already exists: $path");
        }
        $parent = dirname($path);
        $directory = $this->sitePath($parent, true);
        foreach (new \FilesystemIterator($directory) as $item) {
            if (strcasecmp($item->getFilename(), basename($path)) === 0) {
                throw new Problem("Image destination has a case-insensitive collision: $path");
            }
        }
    }

    private function sitePath(string $path, bool $directory = false, bool $allowMissingParents = false): string
    {
        if (!$this->validPath($path, $directory) || $this->isReserved($path)) {
            throw new Problem('Invalid relative site path.');
        }
        clearstatcache(true);
        $parts = explode('/', $path);
        $absolute = $this->root;
        foreach ($parts as $index => $part) {
            $absolute .= '/' . $part;
            if (is_link($absolute)) {
                throw new Problem("Symbolic links are forbidden in site paths: $path");
            }
            if ($directory || $index < count($parts) - 1) {
                $real = realpath($absolute);
                if ($real === false && $allowMissingParents && !file_exists($absolute)) {
                    continue;
                }
                if ($real === false || !is_dir($absolute) || strcasecmp(str_replace('\\', '/', $real), $absolute) !== 0) {
                    throw new Problem("Invalid or missing directory in site path: $path");
                }
            } elseif (file_exists($absolute) && (!is_file($absolute) || lstat($absolute)['nlink'] > 1)) {
                throw new Problem("Site path must be an ordinary file: $path");
            }
        }
        return $absolute;
    }

    private function isReserved(string $path): bool
    {
        return $this->reservedPath !== '' && str_starts_with(strtolower($path) . '/', strtolower($this->reservedPath) . '/');
    }

    private function validPath(string $path, bool $directory, bool $write = false): bool
    {
        $segment = self::SEGMENT;
        $suffix = $directory ? '' : '\.[a-zA-Z0-9]{1,8}';
        $stem = $directory || $write ? $segment : "$segment(?:\.$segment)*";
        return strlen($path) <= 240 && preg_match("~^(?:$segment/)*$stem$suffix$~D", $path) === 1
            && !preg_match('~(?:^|/)(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:/|\.|$)~i', $path);
    }

    private function extension(string $path): string
    {
        return strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }

    private function requireExtension(mixed $path, array $extensions, bool $write = false): void
    {
        if (!is_string($path) || !$this->validPath($path, false, $write) || !in_array($this->extension($path), $extensions, true)) {
            throw new Problem('Invalid site path or unsupported file type.');
        }
    }

    private function requireId(string $id): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) {
            throw new Problem('Invalid preview or publication ID.');
        }
    }

    private function requireImageId(string $id): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) {
            throw new Problem('Invalid staged image ID.');
        }
    }

    private function publicImage(array $image): array
    {
        return array_intersect_key($image, array_flip(['imageId', 'path', 'mime', 'width', 'height', 'size', 'sha256']));
    }

    private function imageResult(string $draftId, array $draft, array $image): array
    {
        return ['id' => $draftId, 'revision' => $this->revision($draft)] + $this->publicImage($image);
    }

    private static function directory(string $path): string
    {
        $absolute = $path === '' ? false : realpath($path);
        if ($absolute === false || !is_dir($absolute) || in_array($absolute, ['/', '\\'], true)
            || preg_match('~^[A-Za-z]:[\\\\/]?$~', $absolute)) {
            throw new Problem('Configure an existing dedicated directory.');
        }
        return str_replace('\\', '/', $absolute);
    }

    public function recoverInterruptedPublication(): void
    {
        $this->locked(static fn () => [], recover: true);
    }

    /** @param resource $gate */
    private function markReadGate($gate, string $marker): void
    {
        if (!rewind($gate) || !ftruncate($gate, 0) || fwrite($gate, $marker) !== strlen($marker) || !fsync($gate)) {
            throw new Problem('Could not update the publication read gate.');
        }
    }

    private function locked(callable $action, bool $recover = false): array
    {
        $lock = @fopen($this->state . '/write.lock', 'c');
        if ($lock === false) {
            throw new Problem('Cannot open private state lock. Check directory permissions.');
        }
        $gate = null;
        $closed = false;
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new Problem('Could not acquire publication lock.');
            }
            if ($recover && $this->readGate !== null) {
                clearstatcache(true, $this->readGate);
                $expected = @lstat($this->readGate);
                if ($expected === false || ($expected['mode'] & 0170000) !== 0100000 || $expected['nlink'] !== 1) {
                    throw new Problem('Publication read gate is unsafe.');
                }
                $gate = @fopen($this->readGate, 'r+b');
                $actual = $gate === false ? false : fstat($gate);
                if ($actual === false || $actual['dev'] !== $expected['dev'] || $actual['ino'] !== $expected['ino']
                    || $actual['nlink'] !== 1 || !flock($gate, LOCK_EX)) {
                    throw new Problem('Could not lock the publication read gate.');
                }
                $this->markReadGate($gate, "pending\n");
                $closed = true;
            }
            if ($this->load('pending') !== null) {
                if (!$recover) {
                    throw new Problem('A publication needs recovery. Retry publish or rollback before staging another preview.');
                }
                // An interrupted create may still have a second link in private staging.
                foreach (glob($this->state . '/write-*') ?: [] as $temporary) {
                    if (preg_match('/^write-[a-f0-9]{32}$/D', basename($temporary)) && !@unlink($temporary)) {
                        throw new Problem('Could not clear interrupted staging files.');
                    }
                }
                $this->recover();
            }
            $this->pruneDrafts();
            return $action();
        } finally {
            try {
                if (is_resource($gate)) {
                    try {
                        clearstatcache(true, $this->state . '/pending.json');
                        if ($closed && !file_exists($this->state . '/pending.json')) {
                            $this->markReadGate($gate, "ready\n");
                        }
                    } finally {
                        fclose($gate);
                    }
                }
            } finally {
                fclose($lock);
            }
        }
    }

    private function load(string $name): ?array
    {
        $path = "$this->state/$name.json";
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return null;
        }
        $json = @file_get_contents($path);
        if ($json === false) {
            throw new Problem('Could not read private state.');
        }
        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    private function save(string $name, array $data): void
    {
        $this->replace("$this->state/$name.json", json_encode($data, JSON_THROW_ON_ERROR), 0600);
    }

    private function pruneDrafts(): void
    {
        $referenced = [];
        $canRemoveOrphans = true;
        foreach (glob($this->state . '/draft-*.json') ?: [] as $path) {
            $name = basename($path);
            if (preg_match('/^draft-([a-f0-9]{32})\.json$/D', $name, $match) !== 1) {
                continue;
            }
            $json = @file_get_contents($path);
            try {
                $draft = is_string($json) ? json_decode($json, true, flags: JSON_THROW_ON_ERROR) : null;
            } catch (\JsonException) {
                $draft = null;
            }
            if (!is_array($draft) || !is_array($draft['images'] ?? []) || !array_is_list($draft['images'] ?? [])) {
                $canRemoveOrphans = false;
                continue;
            }
            $retired = ($draft['expires'] ?? PHP_INT_MAX) < time()
                || is_file("$this->state/publication-{$match[1]}.json");
            foreach (($draft['images'] ?? []) as $image) {
                $blob = $this->stagedImageBlob($match[1], $image);
                if ($blob === null) {
                    $canRemoveOrphans = false;
                    continue;
                }
                if ($retired) {
                    @unlink("$this->state/$blob");
                } else {
                    $referenced[$blob] = true;
                }
            }
            if ($retired) {
                @unlink($path);
            }
        }
        if (!$canRemoveOrphans) {
            return;
        }
        foreach (glob($this->state . '/image-*.bin') ?: [] as $path) {
            $blob = basename($path);
            if (preg_match('/^image-[a-f0-9]{32}-[a-f0-9]{32}-[a-f0-9]{64}\.bin$/D', $blob) === 1
                && !isset($referenced[$blob])) {
                @unlink($path);
            }
        }
    }

    private function stagedImageBlob(string $draftId, mixed $image): ?string
    {
        if (!is_array($image) || !is_string($image['imageId'] ?? null) || !is_string($image['sha256'] ?? null)) {
            return null;
        }
        $expected = "image-$draftId-{$image['imageId']}-{$image['sha256']}.bin";
        return ($image['blob'] ?? null) === $expected
            && preg_match('/^image-[a-f0-9]{32}-[a-f0-9]{32}-[a-f0-9]{64}\.bin$/D', $expected) === 1
            ? $expected : null;
    }

    private function replace(string $destination, string $content, int $mode, bool $create = false,
        ?callable $beforeInstall = null, ?callable $afterInstall = null): void
    {
        $temporary = $this->state . '/write-' . bin2hex(random_bytes(16));
        $file = @fopen($temporary, 'xb');
        if ($file === false) {
            throw new Problem('Cannot create private staging file.');
        }
        try {
            try {
                if (fwrite($file, $content) !== strlen($content) || !@chmod($temporary, $mode) || !fsync($file)) {
                    throw new Problem('Could not write the entire staging file.');
                }
            } finally {
                fclose($file);
            }
            if ($beforeInstall !== null) {
                $beforeInstall();
            }
            // A hard link installs new files atomically and cannot overwrite an existing path.
            if (!($create ? @link($temporary, $destination) : @rename($temporary, $destination))) {
                throw new Problem($create ? 'Could not install a new file.' : 'Could not replace an existing file.');
            }
            if ($afterInstall !== null) {
                $afterInstall();
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private function parentIdentity(string $path): array
    {
        $parent = dirname($path);
        $absolute = $parent === '.' ? $this->root : $this->sitePath($parent, true);
        return $this->directoryIdentity($absolute)
            ?? throw new Problem("Could not identify destination directory: $path");
    }

    private function verifyParentIdentity(string $path, array $expected): void
    {
        if ($this->parentIdentity($path) !== $expected) {
            throw new Problem("Destination directory changed during publication: $path");
        }
    }
}
