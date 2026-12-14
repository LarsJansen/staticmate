<?php
declare(strict_types=1);

namespace StaticMate;

use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class ApprovalServer
{
    private const COOKIE = 'StaticMateApproval';

    public function __construct(
        private readonly Site $site,
        private readonly ApprovalStore $store,
        private readonly ?string $ownerPasswordHash,
        private readonly string $serviceOrigin,
        private readonly string $prefix,
        private readonly ?string $managedTarget = null,
    ) {
    }

    public function handles(string $path): bool
    {
        return preg_match('~^/review/[a-f0-9]{32}(?:(?:/asset/[a-f0-9]{32})|(?:/text/[0-9]{1,3}/(?:before|after)))?$~D', $path) === 1;
    }

    public function handle(ServerRequestInterface $request, string $path): ResponseInterface
    {
        if (preg_match('~^/review/([a-f0-9]{32})/text/([0-9]{1,3})/(before|after)$~D', $path, $text)) {
            if ($request->getMethod() !== 'GET') {
                return $this->html('Method not allowed.', 405, ['Allow' => 'GET']);
            }
            try {
                $content = $this->site->requestText($text[1], (int) $text[2], $text[3]);
            } catch (Problem) {
                return $this->html('Review source unavailable.', 404);
            }
            return new Response(200, $this->secureHeaders() + ['Content-Type' => 'text/plain; charset=utf-8',
                'Content-Length' => (string) strlen($content)], $content);
        }
        if (preg_match('~^/review/([a-f0-9]{32})/asset/([a-f0-9]{32})$~D', $path, $asset)) {
            if ($request->getMethod() !== 'GET') {
                return $this->html('Method not allowed.', 405, ['Allow' => 'GET']);
            }
            try {
                $image = $this->site->requestAsset($asset[1], $asset[2]);
            } catch (Problem) {
                return $this->html('Review asset unavailable.', 404);
            }
            return new Response(200, $this->secureHeaders() + ['Content-Type' => $image['mime'],
                'Content-Length' => (string) $image['size']], $image['bytes']);
        }
        if (!preg_match('~^/review/([a-f0-9]{32})$~D', $path, $match)) {
            return $this->html('Not found.', 404);
        }
        $requestId = $match[1];
        if ($request->getMethod() === 'GET') {
            return $this->review($request, $requestId);
        }
        if ($request->getMethod() === 'POST') {
            return $this->approve($request, $requestId);
        }
        return $this->html('Method not allowed.', 405, ['Allow' => 'GET, POST']);
    }

    private function review(ServerRequestInterface $request, string $requestId): ResponseInterface
    {
        try {
            $review = $this->site->requestReview($requestId, $this->peer($request));
        } catch (Problem) {
            return $this->html('Review unavailable.', 404);
        }
        if ($review['status'] !== 'pending') {
            return $this->html($this->resultPage($review['status'], $review['publicationId']), 200, raw: true);
        }
        $session = $review['session'];
        if ($session === null) {
            return $this->html('Review temporarily limited. Try again later.', 429, ['Retry-After' => '900']);
        }
        $form = '';
        if ($this->ownerPasswordHash === null) {
            $form = '<p>Owner approval password is not configured. Publication is disabled.</p>';
        } else {
            $action = $this->prefix . '/review/' . $requestId;
            $label = $review['type'] === 'rollback' ? 'Approve rollback'
                : (($review['articleOperation'] ?? 'create') === 'edit' ? 'Approve article update' : 'Approve and publish');
            $form = '<form method="post" action="' . self::escape($action) . '"><input type="hidden" name="csrf" value="'
                . self::escape($session['csrf']) . '"><label>Owner password <input type="password" name="password" required autocomplete="current-password"></label>'
                . '<button type="submit">' . self::escape($label) . '</button></form>';
        }
        $rows = '';
        $secondaryCount = $review['type'] === 'publication'
            ? count(array_filter($review['files'], static fn (array $file): bool => $file['operation'] === 'updated'))
            : 0;
        $secondaryOpen = false;
        foreach ($review['files'] as $index => $file) {
            $updated = $file['operation'] === 'updated';
            if ($secondaryCount > 0 && $updated && !$secondaryOpen) {
                $rows .= '<details><summary>Additional site updates (' . $secondaryCount
                    . ' files)</summary>';
                $secondaryOpen = true;
            }
            $rows .= '<section><h2>' . self::escape($file['operation'] . ': ' . $file['path']) . '</h2>'
                . '<p>Before SHA-256: ' . self::escape($file['beforeHash'] ?? 'missing') . '</p>'
                . '<p>Before size: ' . self::escape((string) $file['beforeSize']) . ' bytes</p>'
                . '<p>Proposed SHA-256: ' . self::escape($file['afterHash'] ?? 'deleted') . '</p>'
                . '<p>Proposed size: ' . self::escape((string) $file['afterSize']) . ' bytes</p>';
            if (($file['kind'] ?? 'text') === 'image') {
                $asset = $this->prefix . '/review/' . $requestId . '/asset/' . $file['imageId'];
                $rows .= '<p>Image: ' . self::escape($file['mime'] . ', ' . $file['width'] . '×' . $file['height'])
                    . '</p><img src="' . self::escape($asset) . '" alt="Frozen image under review"></section>';
            } else {
                if ($file['before'] !== null && $file['after'] !== null && $file['before'] !== $file['after']) {
                    $rows .= $this->difference($file['before'], $file['after']);
                }
                $inlineLimit = $updated ? 2048 : 524288;
                $rows .= '<details><summary>View source excerpts</summary><h3>Before</h3><pre>' . self::escape($this->bounded($file['before'], $inlineLimit)) . '</pre>'
                    . ($file['before'] === null ? '' : '<p><a target="_blank" rel="noopener noreferrer" href="'
                        . self::escape($this->prefix . "/review/$requestId/text/$index/before")
                        . '">Open complete previous source</a></p>')
                    . '<h3>Proposed</h3><pre>' . self::escape($this->bounded($file['after'], $inlineLimit)) . '</pre>'
                    . ($file['after'] === null ? '' : '<p><a target="_blank" rel="noopener noreferrer" href="'
                        . self::escape($this->prefix . "/review/$requestId/text/$index/after")
                        . '">Open complete proposed source</a></p>') . '</details></section>';
            }
        }
        if ($secondaryOpen) {
            $rows .= '</details>';
        }
        $preview = '';
        if (isset($review['draftId'])) {
            $previewPath = $this->managedTarget === null
                ? $this->prefix . '/preview/' . $review['draftId']
                : $this->prefix . '/review/' . $requestId . '/article';
            $preview = '<h2>Review the finished article</h2><p><a href="' . self::escape($previewPath)
                . '" target="_blank" rel="noopener noreferrer">Open sandboxed article preview</a></p>';
        }
        $heading = $review['type'] === 'rollback' ? 'rollback'
            : (($review['articleOperation'] ?? 'create') === 'edit' ? 'update to existing article' : 'new article publication');
        $body = '<!doctype html><html><head><meta charset="utf-8"><title>Review StaticMate publication</title></head><body><main>'
            . '<h1>Review ' . self::escape($heading) . '</h1>'
            . ($this->managedTarget === null ? '' : '<p>Publication target: ' . self::escape($this->managedTarget) . '</p>')
            . (isset($review['articlePath']) ? '<p>Existing article destination: ' . self::escape($review['articlePath']) . '</p>' : '')
            . '<p>Request: ' . self::escape($requestId)
            . '</p><p>Digest: ' . self::escape($review['digest']) . '</p><p>Expires: ' . self::escape($review['expiresAt'])
            . '</p>' . $preview . $rows . $form . '</main></body></html>';
        return $this->html($body, 200, ['Set-Cookie' => $this->cookie($session['handle'])], raw: true);
    }

    private function difference(string $before, string $after): string
    {
        $prefix = 0;
        $short = min(strlen($before), strlen($after));
        while ($prefix < $short && $before[$prefix] === $after[$prefix]) { ++$prefix; }
        $suffix = 0;
        while ($suffix < $short - $prefix && $before[strlen($before) - 1 - $suffix] === $after[strlen($after) - 1 - $suffix]) { ++$suffix; }
        $start = max(0, $prefix - 160);
        $old = substr($before, $start, strlen($before) - $suffix - $start + 160);
        $new = substr($after, $start, strlen($after) - $suffix - $start + 160);
        return '<h3>Changed source region (from byte ' . $prefix . ')</h3><p>Common leading/trailing source omitted; complete sources remain below.</p>'
            . '<h4>Previous</h4><pre>' . self::escape($this->bounded($old, 16000)) . '</pre>'
            . '<h4>Proposed</h4><pre>' . self::escape($this->bounded($new, 16000)) . '</pre>';
    }

    private function approve(ServerRequestInterface $request, string $requestId): ResponseInterface
    {
        try {
            $status = $this->site->requestStatus($requestId);
        } catch (Problem) {
            return $this->html('Review unavailable.', 404);
        }
        if ($status['status'] !== 'pending') {
            return $this->html('This approval request has already been consumed.', 409);
        }
        if (!hash_equals($this->serviceOrigin, $request->getHeaderLine('Origin'))) {
            return $this->html('Invalid approval origin.', 403);
        }
        if ($this->ownerPasswordHash === null) {
            return $this->html('Owner approval password is not configured.', 503);
        }
        if (strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0])) !== 'application/x-www-form-urlencoded'
            || strlen((string) $request->getBody()) > 16384) {
            return $this->html('Invalid approval form.', 400);
        }
        $form = [];
        parse_str((string) $request->getBody(), $form);
        if (array_diff(array_keys($form), ['csrf', 'password']) !== []
            || !is_string($form['csrf'] ?? null) || !is_string($form['password'] ?? null)) {
            return $this->html('Invalid approval form.', 400);
        }
        $handle = $this->cookieHandle($request->getHeaderLine('Cookie'));
        $session = $handle === null ? null : $this->store->session($handle);
        if ($session === null || !hash_equals($session['request_id'], $requestId)
            || !$this->store->verifyCsrf($handle, $form['csrf'])) {
            return $this->html('Invalid approval session or CSRF token.', 400);
        }
        $peer = $this->peer($request);
        $retry = $this->store->reserveLoginAttempt($handle, $peer);
        if ($retry === null) {
            return $this->html('Approval session already consumed or expired.', 409);
        }
        if ($retry > 0) {
            return $this->html('Authentication temporarily limited.', 429, ['Retry-After' => (string) $retry]);
        }
        if (!password_verify($form['password'], $this->ownerPasswordHash)) {
            return $this->html('Owner authentication failed.', 401);
        }
        if ($this->store->consumeSession($handle, $form['csrf']) === null) {
            return $this->html('Approval session already consumed.', 409);
        }
        $this->store->releaseSuccessfulLogin($peer);
        try {
            $result = $this->site->executeRequest($requestId);
            $label = $status['type'] === 'rollback' ? 'Rolled back' : 'Published';
            return $this->html('<!doctype html><html><body><main><h1>' . $label . '</h1><p>Publication: '
                . self::escape($result['publicationId']) . '</p><p>Paths: ' . self::escape(implode(', ', $result['paths']))
                . '</p></main></body></html>', 200, raw: true);
        } catch (Problem $error) {
            return $this->html('<!doctype html><html><body><main><h1>Publication failed</h1><p>'
                . self::escape($error->getMessage()) . '</p></main></body></html>', 409, raw: true);
        }
    }

    private function bounded(?string $content, int $limit = 524288): string
    {
        if ($content === null) {
            return '(missing)';
        }
        $byteTruncated = strlen($content) > $limit;
        $content = substr($content, 0, $limit);
        $lines = explode("\n", $content);
        if (count($lines) > 2000) {
            $content = implode("\n", array_slice($lines, 0, 2000)) . "\n… truncated …";
        } elseif ($byteTruncated) {
            $content .= "\n… excerpt truncated; use the complete source link …";
        }
        return $content;
    }

    private function resultPage(string $status, string $publicationId): string
    {
        return '<!doctype html><html><body><main><h1>' . self::escape(ucfirst($status)) . '</h1><p>Publication: '
            . self::escape($publicationId) . '</p></main></body></html>';
    }

    private function html(string $body, int $status, array $extra = [], bool $raw = false): ResponseInterface
    {
        $headers = $extra + $this->secureHeaders() + ['Content-Type' => 'text/html; charset=utf-8'];
        return new Response($status, $headers, $raw ? $body : '<!doctype html><html><body><p>' . self::escape($body) . '</p></body></html>');
    }

    private function secureHeaders(): array
    {
        return ['Cache-Control' => 'private, no-store', 'Pragma' => 'no-cache',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive', 'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
            'Referrer-Policy' => 'same-origin', 'X-Content-Type-Options' => 'nosniff'];
    }

    private function cookie(string $handle): string
    {
        $path = $this->prefix === '' ? '/review/' : $this->prefix . '/review/';
        return self::COOKIE . '=' . rawurlencode($handle) . '; Path=' . $path . '; Max-Age=900; Secure; HttpOnly; SameSite=Lax';
    }

    private function cookieHandle(string $cookie): ?string
    {
        foreach (explode(';', $cookie) as $part) {
            [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($name === self::COOKIE && preg_match('/^[a-f0-9]{64}$/D', $value)) {
                return $value;
            }
        }
        return null;
    }

    private function peer(ServerRequestInterface $request): string
    {
        return (string) ($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown');
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
