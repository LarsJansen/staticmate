<?php
declare(strict_types=1);

namespace StaticMate;

use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Tool;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\ClientGateway;
use Mcp\Server\Handler\ToolHandlerInterface;
use Mcp\Server\Server;
use Mcp\Server\Transport\Http\Middleware\CorsMiddleware;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class App
{
    private const MAX_REQUEST_BYTES = 8388608;
    public readonly Site $site;
    private readonly string $siteUrl;
    private readonly string $serviceUrl;
    private readonly string $prefix;
    private readonly ?OAuthServer $oauth;
    private readonly ApprovalServer $approval;
    private readonly ImageProcessor $imageProcessor;
    private readonly ImageDownloader $imageDownloader;
    private readonly int $maxImageBytes;
    private readonly int $maxBase64Chars;

    public function __construct(private readonly array $settings, ?ImageProcessor $imageProcessor = null,
        ?ImageDownloader $imageDownloader = null, private readonly ?ArticleDocument $document = null)
    {
        $this->siteUrl = $this->origin($settings['site_url'] ?? '');
        $this->serviceUrl = $this->origin($settings['service_url'] ?? '');
        $this->prefix = $settings['service_path_prefix'] ?? '';
        if ($this->prefix !== '' && !preg_match('~^(?:/[a-zA-Z0-9_-]{1,63}){1,5}$~D', $this->prefix)) {
            throw new Problem('Use a URL path prefix such as /_staticmate, with no trailing slash.');
        }
        $sameHost = $this->siteUrl === $this->serviceUrl;
        if ($sameHost && $this->prefix === '') {
            throw new Problem('Configure a dedicated service_path_prefix for same-host installation.');
        }
        if (!preg_match('/^[a-zA-Z0-9_-]{32,128}$/D', $settings['mcp_token'] ?? '')) {
            throw new Problem('Configure a randomly generated mcp_token of 32 to 128 URL-safe characters.');
        }
        $oauthConfig = OAuthConfig::fromSettings($settings, $this->serviceUrl, $this->prefix);
        $this->oauth = $oauthConfig === null ? null : new OAuthServer($oauthConfig, new OAuthStore($settings['state_dir']));
        $ownerPasswordHash = $settings['owner_password_hash'] ?? $oauthConfig?->ownerPasswordHash;
        if ($ownerPasswordHash !== null
            && (!is_string($ownerPasswordHash) || (password_get_info($ownerPasswordHash)['algoName'] ?? 'unknown') === 'unknown')) {
            throw new Problem('Configure owner_password_hash using password_hash().');
        }
        $ttl = $settings['approval_request_ttl'] ?? 1800;
        if (!is_int($ttl)) {
            throw new Problem('approval_request_ttl must be from 60 to 86400 seconds.');
        }
        $approvalStore = new ApprovalStore($settings['state_dir'], ttl: $ttl);
        $this->site = new Site($settings, $sameHost ? substr($this->prefix, 1) : '', $approvalStore, $document);
        $this->approval = new ApprovalServer($this->site, $approvalStore, $ownerPasswordHash,
            $this->serviceUrl, $this->prefix, $document?->identity());
        $this->maxImageBytes = $settings['max_image_bytes'] ?? 5242880;
        $maxPixels = $settings['max_image_pixels'] ?? 24000000;
        $downloadHosts = $settings['image_download_hosts'] ?? [];
        if (!is_int($this->maxImageBytes) || !is_int($maxPixels) || !is_array($downloadHosts)) {
            throw new Problem('Image limits and download hosts must be configured explicitly.');
        }
        $this->imageProcessor = $imageProcessor ?? new ImageProcessor($this->maxImageBytes, $maxPixels);
        $this->imageDownloader = $imageDownloader ?? new ImageDownloader($downloadHosts, $this->maxImageBytes);
        $this->maxBase64Chars = min((int) (ceil($this->maxImageBytes / 3) * 4), self::MAX_REQUEST_BYTES - 65536);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $uri = $request->getUri();
        $origin = (string) $uri->withPath('')->withQuery('')->withFragment('')->withUserInfo('');
        if ($origin !== $this->serviceUrl) {
            return new Response(403, body: 'Invalid service host or scheme.');
        }
        $path = $uri->getPath();
        if ($this->oauth !== null && $this->oauth->handles($path)) {
            return $this->oauth->handle($request);
        }
        if ($this->prefix !== '' && !str_starts_with($path, $this->prefix . '/')) {
            return new Response(404, body: 'Not found.');
        }
        $path = substr($path, strlen($this->prefix));
        $auth = $request->getHeaderLine('Authorization');

        if ($this->document !== null && preg_match('~^/review/([a-f0-9]{32})/article$~D', $path, $review)) {
            if ($request->getMethod() !== 'GET') {
                return new Response(405, ['Allow' => 'GET']);
            }
            $headers = $this->privatePreviewHeaders();
            try {
                $frozen = $this->site->frozenArticle($review[1]);
                $reviewUrl = $this->serviceUrl . $this->prefix . '/review/' . $review[1];
                return $this->renderPreview($frozen['path'], $frozen['content'], $frozen['images'],
                    "$reviewUrl/article", "$reviewUrl/asset/", $headers);
            } catch (Problem) {
                return new Response(404, $headers, 'Frozen preview unavailable.');
            }
        }
        if ($this->approval->handles($path)) {
            return $this->approval->handle($request, $path);
        }

        if ($path === '/mcp') {
            $static = hash_equals('Bearer ' . $this->settings['mcp_token'], $auth);
            $oauthAccess = null;
            if (!$static && $this->oauth !== null && preg_match('/^Bearer ([A-Za-z0-9._~-]+)$/D', $auth, $match) === 1) {
                $oauthAccess = $this->oauth->authenticateAccessToken($match[1]);
            }
            if (!$static && $oauthAccess === null) {
                $challenge = $auth === '' || $this->oauth === null ? $this->bearerChallenge() : $this->invalidTokenChallenge();
                return new Response(401, ['WWW-Authenticate' => $challenge, 'Cache-Control' => 'no-store'], 'MCP bearer token required.');
            }
            if ($oauthAccess !== null && !in_array($this->oauth->config->readScope, $oauthAccess['scopes'], true)) {
                return new Response(403, ['WWW-Authenticate' => $this->scopeChallenge([$this->oauth->config->readScope]),
                    'Cache-Control' => 'no-store'], 'OAuth read scope required.');
            }
            return $this->mcp($request, $oauthAccess['scopes'] ?? null)->withHeader('Cache-Control', 'no-store');
        }
        if (preg_match('~^/preview/([a-f0-9]{32})/asset/([a-f0-9]{32})$~D', $path, $match)) {
            if ($request->getMethod() !== 'GET') {
                return new Response(405, ['Allow' => 'GET']);
            }
            $headers = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow, noarchive',
                'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; sandbox; frame-ancestors 'none'"];
            try {
                $image = $this->site->imageAsset($match[1], $match[2]);
            } catch (Problem) {
                return new Response(404, $headers, 'Preview asset unavailable.');
            }
            return new Response(200, $headers + ['Content-Type' => $image['mime'],
                'Content-Length' => (string) $image['size']], $image['bytes']);
        }
        if (preg_match('~^/preview/([a-f0-9]{32})(/changes)?$~D', $path, $match)) {
            if ($request->getMethod() !== 'GET') {
                return new Response(405, ['Allow' => 'GET']);
            }
            $headers = $this->privatePreviewHeaders();
            try {
                $draft = $this->site->preview($match[1]);
            } catch (Problem) {
                return new Response(404, $headers, 'Preview unavailable.');
            }
            $headers['X-StaticMate-Revision'] = $draft['revision'];
            if (isset($match[2])) {
                $review = ['revision' => $draft['revision'], 'files' => array_map(
                    fn ($file) => ['path' => $file['path'], 'before' => $file['before'], 'proposed' => $file['after']],
                    $draft['files'],
                )];
                return new Response(200, $headers + ['Content-Type' => 'text/plain; charset=utf-8'],
                    json_encode($review, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            }
            $previewUrl = $this->serviceUrl . $this->prefix . '/preview/' . $match[1];
            return $this->renderPreview($draft['articlePath'], $draft['files'][0]['after'], $draft['images'] ?? [],
                $previewUrl, "$previewUrl/asset/", $headers);
        }
        return new Response(404, body: 'Not found.');
    }

    private function privatePreviewHeaders(): array
    {
        return ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff'];
    }

    private function renderPreview(string $path, string $content, array $images, string $previewUrl,
        string $assetPrefix, array $headers): ResponseInterface
    {
        $base = '<base href="' . htmlspecialchars($this->articleUrl($path), ENT_QUOTES, 'UTF-8') . '">';
        if ($this->document !== null) {
            $content = $this->document->render($path, $content);
        }
        $html = $this->previewFragments($content, $previewUrl);
        foreach ($images as $image) {
            $asset = $assetPrefix . $image['imageId'];
            $relativePath = '/' . $image['path'];
            if ($this->document === null) {
                $html = str_replace([$this->siteUrl . $relativePath, $relativePath], $asset, $html);
            } else {
                // Keep references in visible copy and code samples verbatim.
                $escaped = htmlspecialchars($asset, ENT_QUOTES, 'UTF-8');
                $html = str_replace([' src="' . $this->siteUrl . $relativePath . '"', ' src="' . $relativePath . '"'],
                    ' src="' . $escaped . '"', $html);
            }
        }
        $html = preg_replace_callback(Site::HEAD_OPENING, fn ($m) => $m[0] . $base, $html, 1);
        $site = $this->siteUrl;
        $service = $this->serviceUrl;
        $headers['Content-Security-Policy'] = "sandbox; default-src 'none'; base-uri $site; style-src $site 'unsafe-inline';"
            . " img-src $site $service data:; font-src $site; media-src $site; form-action 'none'; frame-ancestors 'none'";
        return new Response(200, $headers + ['Content-Type' => 'text/html; charset=utf-8'], $html);
    }

    private function mcp(ServerRequestInterface $request, ?array $oauthScopes): ResponseInterface
    {
        $builder = Server::builder()->setServerInfo($this->document === null ? 'StaticMate' : 'StaticMate · ' . $this->document->identity(), '0.1.1');
        $string = ['type' => 'string'];
        $replacements = ['type' => 'array', 'maxItems' => $this->site->maxReplacements, 'items' => ['type' => 'object',
            'properties' => ['path' => $string, 'content' => $string, 'expectedSha256' => $string],
            'required' => ['path', 'content', 'expectedSha256'], 'additionalProperties' => false]];
        $this->tool($builder, 'inspect_site', 'List public static files and subdirectories one level at a time, sorted by name. Omit directory for the root. Offset starts at 0 and limit defaults to 200 (range 1–200). Repeat with the same directory and limit, using nextOffset as offset, until nextOffset is null.',
            ['directory' => $string, 'offset' => ['type' => 'integer', 'minimum' => 0],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => Site::MAX_INSPECT_LIMIT]],
            [], $this->site->inspectSite(...), oauthScopes: $oauthScopes, readOnly: true);
        $this->tool($builder, 'read_file', 'Read an allowed public text file and its SHA-256 for safe replacement.',
            ['path' => $string], ['path'], $this->site->readFile(...), oauthScopes: $oauthScopes, readOnly: true);
        $draft = ['title' => $string, 'markdown' => $string, 'html' => $string];
        $formats = ['oneOf' => [
            ['required' => ['html'], 'not' => ['anyOf' => [['required' => ['title']], ['required' => ['markdown']]]]],
            ['required' => ['title', 'markdown'], 'not' => ['required' => ['html']]],
        ]];
        $this->tool($builder, 'create_preview', $this->document?->instructions() ?? ($this->site->osjPublishingEnabled()
                ? 'Create a NEW OSJ article; existing paths are rejected. Supply title AND markdown with NO html (recommended), OR standalone complete html with NO title/markdown. OSJ renders the theme and metadata automatically for Markdown. Use edit_article for a published article.'
                : 'Stage a new article. Supply complete html or both title and markdown. An articlePath like new-article/index.html is supported.'),
            ['articlePath' => $string] + $draft, ['articlePath'], $this->createPreview(...), $formats, $oauthScopes, destructive: false);
        $this->tool($builder, 'edit_article', 'Open an EXISTING published article as a private, unchanged editing preview. Supply its relative HTML articlePath (category/slug/index.html for OSJ). Returns original content, SHA-256, revision, previewUrl and articleUrl. Use update_preview patches for targeted changes; opening does not publish. Reopen after a concurrent public change; stale edits cannot overwrite newer versions.',
            ['articlePath' => $string], ['articlePath'], $this->editArticle(...), oauthScopes: $oauthScopes);
        $editFields = ['patches' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 64,
            'items' => ['type' => 'object', 'properties' => ['find' => $string, 'replace' => $string],
                'required' => ['find', 'replace'], 'additionalProperties' => false]],
            'metadata' => ['type' => 'object', 'minProperties' => 1,
                'properties' => ['title' => $string, 'description' => $string], 'additionalProperties' => false],
            'featuredImage' => ['type' => 'object', 'properties' => ['imageId' => $string, 'alt' => $string],
                'required' => ['imageId', 'alt'], 'additionalProperties' => false],
            'removeFeaturedImage' => ['type' => 'boolean', 'const' => true]];
        $targetKeys = array_keys($editFields);
        $updateFormats = ['oneOf' => [
            ['required' => ['html'], 'not' => ['anyOf' => array_map(static fn ($key) => ['required' => [$key]], ['title', 'markdown', ...$targetKeys])]],
            ['required' => ['title', 'markdown'], 'not' => ['anyOf' => array_map(static fn ($key) => ['required' => [$key]], ['html', ...$targetKeys])]],
            ['anyOf' => array_map(static fn ($key) => ['required' => [$key]], $targetKeys),
                'not' => ['anyOf' => [['required' => ['html']], ['required' => ['title']], ['required' => ['markdown']],
                    ['required' => ['featuredImage', 'removeFeaturedImage']]]]],
        ]];
        $this->tool($builder, 'update_preview', $this->document?->instructions() ?? 'Revise a private preview. Choose exactly ONE mode: standalone complete html (no title/markdown/targeted fields); title AND markdown (no html/targeted fields, deliberately replaces the entire entry-content); OR targeted patches/metadata/featuredImage/removeFeaturedImage (edit_article previews only). Each patch {find,replace} must match exactly once. metadata {title,description} updates SEO/social/schema fields. For an OSJ featured image, upload_image first, then featuredImage {imageId,alt}; removeFeaturedImage:true removes references, never public image files. Targeted fields may be combined except add/remove featured image. Preserve canonical URL, publication date, author and identifiers. Review the returned revision; pass all referenced staged imageIds to request_publication.',
            ['id' => $string] + $draft + $editFields, ['id'], $this->updatePreview(...), $updateFormats, $oauthScopes, destructive: true);
        $file = ['type' => 'object', 'properties' => [
            'download_url' => ['type' => 'string', 'maxLength' => 4096],
            'file_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 512],
            'mime_type' => ['type' => 'string', 'maxLength' => 512],
            'file_name' => ['type' => 'string', 'maxLength' => 512],
        ], 'required' => ['download_url', 'file_id'], 'additionalProperties' => false];
        $source = ['oneOf' => [
            ['required' => ['file'], 'not' => ['required' => ['base64']]],
            ['required' => ['base64'], 'not' => ['required' => ['file']]],
        ]];
        $now = time();
        $diagnosticsUntil = $this->settings['image_upload_diagnostics_until'] ?? null;
        if (is_int($diagnosticsUntil) && $diagnosticsUntil > $now && $diagnosticsUntil - $now <= 600
            && $oauthScopes !== null && in_array($this->oauth->config->writeScope, $oauthScopes, true)) {
            $builder->setSchemaValidator(new ImageUploadDiagnostics(
                $file, $this->imageDownloader, $this->settings['state_dir'] . '/image-upload-diagnostic.log'));
        }
        $this->tool($builder, 'upload_image', 'Stage a JPEG, PNG or WebP privately for an existing preview. Supply exactly one ChatGPT file object or bounded Base64 input.',
            ['id' => $string, 'file' => $file,
                'base64' => ['type' => 'string', 'maxLength' => $this->maxBase64Chars],
                'replaceImageId' => $string], ['id'], $this->uploadImage(...), $source, $oauthScopes,
            meta: ['openai/fileParams' => ['file']]);
        $this->tool($builder, 'list_images', 'List the private images staged for one preview.',
            ['id' => $string], ['id'], $this->listImages(...), oauthScopes: $oauthScopes);
        $this->tool($builder, 'remove_image', 'Remove one private staged image from a preview.',
            ['id' => $string, 'imageId' => $string], ['id', 'imageId'], $this->removeImage(...),
            oauthScopes: $oauthScopes, destructive: true);
        $this->tool($builder, 'request_publication', ($this->site->osjPublishingEnabled()
                ? 'Freeze this exact new-article or existing-article edit revision and all referenced staged imageIds. StaticMate prepares affected homepage/category/author/tag archives, pagination, existing RSS entries, sitemap and search-index changes automatically; omit replacements. Stale existing-article edits are rejected. Independent browser password approval is required; this tool never publishes.'
                : 'Freeze this exact article revision, selected staged images, and all replacements for independent owner approval in a browser. This tool never publishes public files.'),
            ['id' => $string, 'revision' => $string,
                'imageIds' => ['type' => 'array', 'maxItems' => 64, 'uniqueItems' => true, 'items' => $string],
                'replacements' => $replacements],
            ['id', 'revision'], $this->requestPublication(...), oauthScopes: $oauthScopes);
        $this->tool($builder, 'request_rollback', 'Freeze the exact consequences of rolling back a publication for independent owner approval in a browser. This tool never changes public files.',
            ['publicationId' => $string], ['publicationId'], $this->requestRollback(...), oauthScopes: $oauthScopes);
        $this->tool($builder, 'get_request_status', 'Read pending, published, failed, or stale state for a publication or rollback request. This tool cannot approve or execute it.',
            ['requestId' => $string], ['requestId'], $this->requestStatus(...), oauthScopes: $oauthScopes, readOnly: true);

        $factory = new Psr17Factory();
        $transport = new StreamableHttpTransport($request, $factory, $factory, middleware: [
            new CorsMiddleware(),
            new DnsRebindingProtectionMiddleware(allowedHosts: [$request->getUri()->getHost()]),
        ], maxBodyBytes: self::MAX_REQUEST_BYTES);
        return $builder->build()->run($transport);
    }

    private function tool(\Mcp\Server\Builder $builder, string $name, string $description, array $properties, array $required,
        callable $action, array $constraints = [], ?array $oauthScopes = null, bool $readOnly = false,
        bool $destructive = false, array $meta = []): void
    {
        $schema = ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false] + $constraints;
        $annotations = new ToolAnnotations(readOnlyHint: $readOnly, destructiveHint: $destructive,
            idempotentHint: $readOnly, openWorldHint: false);
        $requiredScopes = [];
        $definition = null;
        if ($this->oauth !== null) {
            $requiredScopes = [$this->oauth->config->readScope];
            if (!$readOnly) {
                $requiredScopes[] = $this->oauth->config->writeScope;
            }
            $definition = new SecuredTool($name, $schema, $description, $annotations,
                [['type' => 'oauth2', 'scopes' => $requiredScopes]], $meta);
        }
        $definition ??= new Tool($name, null, $schema, $description, $annotations, meta: $meta === [] ? null : $meta);
        $challenge = $requiredScopes === [] ? null : $this->scopeChallenge($requiredScopes);
        $builder->add($definition, new class ($action, $oauthScopes, $requiredScopes, $challenge) implements ToolHandlerInterface {
            public function __construct(
                private readonly \Closure $action,
                private readonly ?array $oauthScopes,
                private readonly array $requiredScopes,
                private readonly ?string $challenge,
            ) {}

            public function execute(array $arguments, ClientGateway $gateway): CallToolResult
            {
                if ($this->oauthScopes !== null && array_diff($this->requiredScopes, $this->oauthScopes) !== []) {
                    return new CallToolResult([new TextContent('Additional OAuth scope required.')], isError: true,
                        meta: ['mcp/www_authenticate' => [$this->challenge]]);
                }
                try {
                    $result = ($this->action)(...$arguments);
                    return new CallToolResult([new TextContent(json_encode($result, JSON_THROW_ON_ERROR))], structuredContent: $result);
                } catch (Problem $error) {
                    return new CallToolResult([new TextContent($error->getMessage())], isError: true,
                        structuredContent: ['error' => $error->getMessage()]);
                }
            }
        });
    }

    private function bearerChallenge(): string
    {
        if ($this->oauth === null) {
            return 'Bearer';
        }
        return 'Bearer resource_metadata="' . $this->oauth->config->protectedResourceMetadataUrl
            . '", scope="' . $this->oauth->config->readScope . '"';
    }

    private function invalidTokenChallenge(): string
    {
        return 'Bearer error="invalid_token", resource_metadata="' . $this->oauth->config->protectedResourceMetadataUrl
            . '", error_description="The OAuth access token is invalid, expired, or revoked"';
    }

    private function scopeChallenge(array $scopes): string
    {
        return 'Bearer error="insufficient_scope", scope="' . implode(' ', $scopes) . '", resource_metadata="'
            . $this->oauth->config->protectedResourceMetadataUrl . '", error_description="Additional OAuth scope required"';
    }

    private function createPreview(string $articlePath, ?string $title = null, ?string $markdown = null, ?string $html = null): array
    {
        return $this->previewUrls($this->site->createPreview($articlePath, $title, $markdown, $html));
    }

    private function editArticle(string $articlePath): array
    {
        return $this->previewUrls($this->site->editArticle($articlePath));
    }

    private function updatePreview(string $id, ?string $title = null, ?string $markdown = null, ?string $html = null,
        array $patches = [], mixed $metadata = [], mixed $featuredImage = null, bool $removeFeaturedImage = false): array
    {
        return $this->previewUrls($this->site->updatePreview($id, $title, $markdown, $html,
            $patches, (array) $metadata, $featuredImage === null ? null : (array) $featuredImage, $removeFeaturedImage));
    }

    private function uploadImage(string $id, mixed $file = null, ?string $base64 = null,
        ?string $replaceImageId = null): array
    {
        if (($file === null) === ($base64 === null)) {
            throw new Problem('Supply exactly one image source: file or base64.');
        }
        $source = [];
        if ($file !== null) {
            if (is_object($file)) {
                $file = get_object_vars($file);
            }
            if (!is_array($file)) {
                throw new Problem('Invalid bounded ChatGPT file input.');
            }
            if (array_diff(array_keys($file), ['download_url', 'file_id', 'mime_type', 'file_name']) !== []
                || !is_string($file['download_url'] ?? null) || strlen($file['download_url']) > 4096
                || !is_string($file['file_id'] ?? null) || $file['file_id'] === '' || strlen($file['file_id']) > 512) {
                throw new Problem('Invalid bounded ChatGPT file input.');
            }
            foreach (['mime_type' => 'declaredMime', 'file_name' => 'fileName'] as $input => $stored) {
                if (isset($file[$input]) && (!is_string($file[$input]) || strlen($file[$input]) > 512)) {
                    throw new Problem('Invalid bounded ChatGPT file input.');
                }
                if (isset($file[$input])) {
                    $source[$stored] = $file[$input];
                }
            }
            $source['fileId'] = $file['file_id'];
            $bytes = $this->imageDownloader->download($file['download_url']);
        } else {
            $limit = $this->maxBase64Chars;
            if ($base64 === '' || strlen($base64) > $limit || preg_match('/^[A-Za-z0-9+\/]*={0,2}$/D', $base64) !== 1) {
                throw new Problem('Invalid or oversized canonical Base64 image input.');
            }
            $bytes = base64_decode($base64, true);
            if (!is_string($bytes) || strlen($bytes) > $this->maxImageBytes || !hash_equals(base64_encode($bytes), $base64)) {
                throw new Problem('Invalid or oversized canonical Base64 image input.');
            }
        }
        return $this->imageUrls($id, $this->site->stageImage($id, $this->imageProcessor->normalize($bytes), $source, $replaceImageId));
    }

    private function listImages(string $id): array
    {
        $result = $this->site->listImages($id);
        $result['images'] = array_map(fn (array $image): array => $this->imageUrls($id, $image), $result['images']);
        return $result;
    }

    private function removeImage(string $id, string $imageId): array
    {
        $result = $this->site->removeImage($id, $imageId);
        $result['images'] = array_map(fn (array $image): array => $this->imageUrls($id, $image), $result['images']);
        return $result;
    }

    private function imageUrls(string $draftId, array $image): array
    {
        return $image + ['url' => $this->siteUrl . '/' . $image['path'],
            'previewUrl' => $this->serviceUrl . $this->prefix . "/preview/$draftId/asset/" . $image['imageId']];
    }

    private function requestPublication(string $id, string $revision, array $imageIds = [], array $replacements = []): array
    {
        return $this->reviewUrl($this->site->requestPublication($id, $revision, $imageIds, $replacements));
    }

    private function requestStatus(string $requestId): array
    {
        $status = $this->site->requestStatus($requestId);
        if (isset($status['articlePath'])) {
            $status['articleUrl'] = $this->articleUrl($status['articlePath']);
        }
        return $status;
    }

    private function requestRollback(string $publicationId): array
    {
        return $this->reviewUrl($this->site->requestRollback($publicationId));
    }

    private function reviewUrl(array $request): array
    {
        return $request + ['reviewUrl' => $this->serviceUrl . $this->prefix . '/review/' . $request['requestId']];
    }

    private function previewUrls(array $draft): array
    {
        $url = $this->serviceUrl . $this->prefix . '/preview/' . $draft['id'];
        return $draft + ['previewUrl' => $url, 'changesUrl' => "$url/changes",
            'articleUrl' => $this->articleUrl($draft['articlePath'])];
    }

    private function articleUrl(string $path): string
    {
        $url = $this->siteUrl . '/' . $path;
        return str_ends_with($url, '/index.html') ? substr($url, 0, -strlen('index.html')) : $url;
    }

    private function previewFragments(string $html, string $previewUrl): string
    {
        $url = htmlspecialchars($previewUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return preg_replace_callback('~<(?:a|area)\b(?:[^>"\']++|"[^"]*"|\'[^\']*\')*>~is', static function (array $tag) use ($url): string {
            $rewritten = preg_replace_callback('~(\shref\s*=\s*)(["\'])(#[^"\']*)\2~i',
                static fn (array $href): string => $href[1] . $href[2] . $url . $href[3] . $href[2], $tag[0]);
            return preg_replace_callback('~(\shref\s*=\s*)(#[^\s>"\']*)~i',
                static fn (array $href): string => $href[1] . $url . $href[2], $rewritten);
        }, $html);
    }

    private function origin(string $origin): string
    {
        $origin = strtolower(rtrim($origin, '/'));
        if (!preg_match('~^https://[a-z0-9.-]+(?::[0-9]{1,5})?$~D', $origin)
            && !preg_match('~^http://(?:localhost|127\.0\.0\.1)(?::[0-9]{1,5})?$~D', $origin)) {
            throw new Problem('Configure an HTTPS origin with no path, or an HTTP loopback origin for local tests.');
        }
        return (string) new \Nyholm\Psr7\Uri($origin);
    }
}
