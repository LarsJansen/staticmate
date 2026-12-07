<?php
declare(strict_types=1);

namespace StaticMate;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\Uri;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class OAuthServer
{
    private const COOKIE = 'StaticMateOAuth';
    private const MAX_PARAMETER_BYTES = 8192;
    private const MAX_PARAMETERS = 16;
    private readonly string $authorizePath;
    private readonly string $tokenPath;
    private readonly string $revocationPath;
    private readonly string $cookiePath;

    public function __construct(public readonly OAuthConfig $config, private readonly OAuthStore $store)
    {
        $this->authorizePath = (string) parse_url($config->authorizationEndpoint, PHP_URL_PATH);
        $this->tokenPath = (string) parse_url($config->tokenEndpoint, PHP_URL_PATH);
        $this->revocationPath = (string) parse_url($config->revocationEndpoint, PHP_URL_PATH);
        $this->cookiePath = (string) parse_url($config->issuer, PHP_URL_PATH) ?: '/';
    }

    public function handles(string $path): bool
    {
        return in_array($path, [
            $this->config->protectedResourceMetadataPath,
            $this->config->authorizationServerMetadataPath,
            $this->authorizePath,
            $this->tokenPath,
            $this->revocationPath,
        ], true);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if ($path === $this->config->protectedResourceMetadataPath) {
            if ($request->getMethod() !== 'GET') {
                return new Response(405, ['Allow' => 'GET']);
            }
            return $this->json([
                'resource' => $this->config->resource,
                'authorization_servers' => [$this->config->issuer],
                'scopes_supported' => [$this->config->readScope, $this->config->writeScope],
                'bearer_methods_supported' => ['header'],
            ]);
        }
        if ($path === $this->config->authorizationServerMetadataPath) {
            if ($request->getMethod() !== 'GET') {
                return new Response(405, ['Allow' => 'GET']);
            }
            return $this->json([
                'issuer' => $this->config->issuer,
                'authorization_endpoint' => $this->config->authorizationEndpoint,
                'token_endpoint' => $this->config->tokenEndpoint,
                'revocation_endpoint' => $this->config->revocationEndpoint,
                'response_types_supported' => ['code'],
                'grant_types_supported' => ['authorization_code', 'refresh_token'],
                'code_challenge_methods_supported' => ['S256'],
                'scopes_supported' => [$this->config->readScope, $this->config->writeScope],
                'token_endpoint_auth_methods_supported' => ['none'],
                'revocation_endpoint_auth_methods_supported' => ['none'],
                'authorization_response_iss_parameter_supported' => true,
            ]);
        }
        if ($path === $this->authorizePath) {
            return $this->authorize($request);
        }
        if ($path === $this->tokenPath) {
            return $this->token($request);
        }
        if ($path === $this->revocationPath) {
            return $this->revoke($request);
        }
        return new Response(404, body: 'Not found.');
    }

    public function authenticateAccessToken(string $token): ?array
    {
        return $this->store->validateAccessToken($token, $this->config->clientId, $this->config->resource);
    }

    private function token(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getMethod() !== 'POST') {
            return new Response(405, ['Allow' => 'POST']);
        }
        $form = $this->form($request);
        if ($form === null) {
            return $this->oauthError('invalid_request', 'Use one valid application/x-www-form-urlencoded value per parameter.', 400);
        }
        if ($request->getHeaderLine('Authorization') !== '') {
            return $this->invalidClient($request->getHeaderLine('Authorization'));
        }
        if (array_key_exists('client_secret', $form)) {
            return $this->invalidClient();
        }
        if (!is_string($form['client_id'] ?? null) || !hash_equals($this->config->clientId, $form['client_id'])) {
            return $this->invalidClient();
        }
        if (!is_string($form['resource'] ?? null) || !hash_equals($this->config->resource, $form['resource'])) {
            return $this->oauthError('invalid_target', 'The requested resource is not available.', 400);
        }
        $grantType = $form['grant_type'] ?? null;
        try {
            if ($grantType === 'authorization_code') {
                foreach (['code', 'redirect_uri', 'code_verifier'] as $key) {
                    if (!is_string($form[$key] ?? null) || $form[$key] === '') {
                        return $this->oauthError('invalid_request', "Missing $key.", 400);
                    }
                }
                $tokens = $this->store->exchangeCode($form['code'], $this->config->clientId, $form['redirect_uri'],
                    $this->config->resource, $form['code_verifier']);
                return $this->json($tokens);
            }
            if ($grantType === 'refresh_token') {
                if (!is_string($form['refresh_token'] ?? null) || $form['refresh_token'] === '') {
                    return $this->oauthError('invalid_request', 'Missing refresh_token.', 400);
                }
                $scopes = null;
                if (array_key_exists('scope', $form)) {
                    $scopes = $this->parseScopes($form['scope']);
                    if ($scopes === null) {
                        return $this->oauthError('invalid_scope', 'Requested scopes are invalid.', 400);
                    }
                }
                $tokens = $this->store->refresh($form['refresh_token'], $this->config->clientId, $this->config->resource, $scopes);
                return $this->json($tokens);
            }
        } catch (Problem) {
            return $this->oauthError('invalid_grant', 'The authorization grant is invalid, expired, revoked, or already used.', 400);
        }
        return $this->oauthError('unsupported_grant_type', 'Only authorization_code and refresh_token are supported.', 400);
    }

    private function revoke(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getMethod() !== 'POST') {
            return new Response(405, ['Allow' => 'POST']);
        }
        $form = $this->form($request);
        if ($form === null) {
            return $this->oauthError('invalid_request', 'Use one valid application/x-www-form-urlencoded value per parameter.', 400);
        }
        if ($request->getHeaderLine('Authorization') !== '') {
            return $this->invalidClient($request->getHeaderLine('Authorization'));
        }
        if (array_key_exists('client_secret', $form) || !is_string($form['client_id'] ?? null)
            || !hash_equals($this->config->clientId, $form['client_id'])) {
            return $this->invalidClient();
        }
        if (!is_string($form['token'] ?? null) || $form['token'] === '') {
            return $this->oauthError('invalid_request', 'Missing token.', 400);
        }
        $this->store->revokeToken($form['token']);
        return new Response(200, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    private function authorize(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getMethod() === 'GET') {
            return $this->beginAuthorization($request);
        }
        if ($request->getMethod() !== 'POST') {
            return new Response(405, ['Allow' => 'GET, POST']);
        }
        $form = $this->form($request);
        if ($form === null) {
            return $this->browserError('A valid form submission is required.', 400);
        }
        $handle = $request->getCookieParams()[self::COOKIE] ?? '';
        $session = is_string($handle) ? $this->store->session($handle) : null;
        $csrf = $form['csrf'] ?? null;
        if ($session === null || !is_string($csrf) || !$this->store->verifyCsrf($handle, $csrf)) {
            return $this->browserError('Invalid or expired authorization session.', 400);
        }
        $action = $form['action'] ?? '';
        if ($action === 'login') {
            return $this->login($request, $handle, $csrf, $session, $form);
        }
        if (!($session['authenticated'] ?? false) || !in_array($action, ['allow', 'cancel'], true)) {
            return $this->browserError('Invalid authorization action.', 400);
        }
        $authorization = $this->store->consumeSession($handle, $csrf);
        if ($authorization === null) {
            return $this->browserError('Invalid or expired authorization session.', 400);
        }
        if ($action === 'cancel') {
            return $this->redirect($authorization['redirect_uri'], [
                'error' => 'access_denied', 'state' => $authorization['state'], 'iss' => $this->config->issuer,
            ], clearCookie: true);
        }
        $issued = $this->store->authorize($authorization);
        return $this->redirect($authorization['redirect_uri'], [
            'code' => $issued['code'], 'state' => $authorization['state'], 'iss' => $this->config->issuer,
        ], clearCookie: true);
    }

    private function beginAuthorization(ServerRequestInterface $request): ResponseInterface
    {
        $query = $this->parameters($request->getUri()->getQuery());
        if ($query === null) {
            return $this->browserError('Invalid OAuth request parameters.', 400);
        }
        $redirect = $query['redirect_uri'] ?? null;
        $state = is_string($query['state'] ?? null) ? $query['state'] : '';
        if (!is_string($redirect) || !$this->config->allowsRedirect($redirect)
            || !is_string($query['client_id'] ?? null) || !hash_equals($this->config->clientId, $query['client_id'])) {
            return $this->browserError('Invalid OAuth client or redirect URI.', 400);
        }
        $error = null;
        if (($query['response_type'] ?? null) !== 'code') {
            $error = 'unsupported_response_type';
        } elseif (!is_string($query['resource'] ?? null) || !hash_equals($this->config->resource, $query['resource'])) {
            $error = 'invalid_target';
        } elseif (!is_string($query['code_challenge'] ?? null) || preg_match('/^[A-Za-z0-9_-]{43}$/D', $query['code_challenge']) !== 1
            || ($query['code_challenge_method'] ?? null) !== 'S256') {
            $error = 'invalid_request';
        } elseif ($state === '' || strlen($state) > 512) {
            $error = 'invalid_request';
        }
        $scopes = $this->parseScopes($query['scope'] ?? null);
        if ($scopes === null) {
            $error ??= 'invalid_scope';
        }
        if ($error !== null) {
            return $this->redirect($redirect, ['error' => $error, 'state' => $state, 'iss' => $this->config->issuer]);
        }
        $authorization = [
            'client_id' => $this->config->clientId,
            'redirect_uri' => $redirect,
            'resource' => $this->config->resource,
            'scopes' => $scopes,
            'state' => $state,
            'code_challenge' => $query['code_challenge'],
        ];
        $peer = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown');
        $session = $this->store->createSession($authorization, $peer);
        if ($session === null) {
            return $this->html($this->loginPage(''), 429, null, ['Retry-After' => '60']);
        }
        return $this->html($this->loginPage($session['csrf']), 200, $this->cookie($session['handle']));
    }

    private function login(ServerRequestInterface $request, string $handle, string $csrf, array $session, array $form): ResponseInterface
    {
        $peer = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown');
        $retry = $this->store->reserveLoginAttempt($handle, $peer);
        if ($retry === null) {
            return $this->browserError('Invalid or expired authorization session.', 400);
        }
        if ($retry > 0) {
            return $this->html($this->loginPage($csrf, true), 429, null, ['Retry-After' => (string) $retry]);
        }
        $password = $form['password'] ?? null;
        if (!is_string($password) || !password_verify($password, $this->config->ownerPasswordHash)) {
            $retry = $this->store->loginRetryAfter($handle, $peer);
            return $this->html($this->loginPage($csrf, true), $retry > 0 ? 429 : 401, null,
                $retry > 0 ? ['Retry-After' => (string) $retry] : []);
        }
        $rotated = $this->store->authenticateSession($handle);
        if ($rotated === null) {
            return $this->browserError('Invalid or expired authorization session.', 400);
        }
        return $this->html($this->consentPage($session['authorization'], $rotated['csrf']), 200, $this->cookie($rotated['handle']));
    }

    private function parseScopes(mixed $scope): ?array
    {
        if (!is_string($scope) || trim($scope) !== $scope || $scope === '') {
            return null;
        }
        $scopes = explode(' ', $scope);
        if (count(array_unique($scopes)) !== count($scopes) || !in_array($this->config->readScope, $scopes, true)
            || array_diff($scopes, [$this->config->readScope, $this->config->writeScope]) !== []) {
            return null;
        }
        return $scopes;
    }

    private function form(ServerRequestInterface $request): ?array
    {
        if (strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0])) !== 'application/x-www-form-urlencoded') {
            return null;
        }
        return $this->parameters((string) $request->getBody());
    }

    private function parameters(string $encoded): ?array
    {
        if (strlen($encoded) > self::MAX_PARAMETER_BYTES) {
            return null;
        }
        if ($encoded === '') {
            return [];
        }
        $parameters = [];
        $fields = explode('&', $encoded);
        if (count($fields) > self::MAX_PARAMETERS) {
            return null;
        }
        foreach ($fields as $field) {
            if ($field === '') {
                return null;
            }
            [$rawName, $rawValue] = array_pad(explode('=', $field, 2), 2, '');
            if (preg_match('/%(?![0-9A-Fa-f]{2})/', $rawName) === 1 || preg_match('/%(?![0-9A-Fa-f]{2})/', $rawValue) === 1) {
                return null;
            }
            $name = urldecode($rawName);
            if ($name === '' || array_key_exists($name, $parameters)) {
                return null;
            }
            $parameters[$name] = urldecode($rawValue);
        }
        return $parameters;
    }

    private function loginPage(string $csrf, bool $failed = false): string
    {
        $message = $failed ? '<p>Authentication failed or temporarily limited.</p>' : '';
        return '<!doctype html><html><head><meta charset="utf-8"><title>Authorize ChatGPT</title></head><body>'
            . '<main><h1>Authorize ChatGPT</h1>' . $message . '<form method="post" action="' . self::escape($this->authorizePath) . '">'
            . '<input type="hidden" name="action" value="login"><input type="hidden" name="csrf" value="' . self::escape($csrf) . '">'
            . '<label>Owner password <input type="password" name="password" required autocomplete="current-password"></label>'
            . '<button type="submit">Continue</button></form></main></body></html>';
    }

    private function consentPage(array $authorization, string $csrf): string
    {
        $permissions = in_array($this->config->writeScope, $authorization['scopes'], true)
            ? 'Read the site and prepare or execute approved site changes.' : 'Inspect and read the site only.';
        return '<!doctype html><html><head><meta charset="utf-8"><title>Allow access</title></head><body><main>'
            . '<h1>Allow access</h1><p>Client: ' . self::escape($authorization['client_id']) . '</p><p>Resource: '
            . self::escape($authorization['resource']) . '</p><p>' . self::escape($permissions) . '</p>'
            . '<p>Publication and rollback still require explicit approval.</p><form method="post" action="'
            . self::escape($this->authorizePath) . '"><input type="hidden" name="csrf" value="'
            . self::escape($csrf) . '"><button name="action" value="allow" type="submit">Allow</button>'
            . '<button name="action" value="cancel" type="submit">Cancel</button></form></main></body></html>';
    }

    private function json(array $data, int $status = 200, array $extra = []): ResponseInterface
    {
        return new Response($status, $extra + ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store', 'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff'], json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function oauthError(string $error, string $description, int $status): ResponseInterface
    {
        return $this->json(['error' => $error, 'error_description' => $description], $status);
    }

    private function invalidClient(string $authorization = ''): ResponseInterface
    {
        $headers = [];
        $status = 400;
        if ($authorization !== '') {
            $status = 401;
            $scheme = preg_match('/^([A-Za-z][A-Za-z0-9+.-]*)[ \t]/D', $authorization, $match) === 1 ? $match[1] : 'Basic';
            $headers['WWW-Authenticate'] = $scheme . ' realm="StaticMate OAuth"';
        }
        return $this->json(['error' => 'invalid_client',
            'error_description' => 'This public client does not use client authentication.'], $status, $headers);
    }

    private function html(string $html, int $status, ?string $cookie = null, array $extra = []): ResponseInterface
    {
        $formActions = implode(' ', array_merge(["'self'"], $this->callbackOrigins()));
        $headers = $extra + [
            'Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store', 'Pragma' => 'no-cache',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive', 'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "default-src 'none'; form-action $formActions; frame-ancestors 'none'; base-uri 'none'",
            'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff',
        ];
        if ($cookie !== null) {
            $headers['Set-Cookie'] = $cookie;
        }
        return new Response($status, $headers, $html);
    }

    /** @return list<string> */
    private function callbackOrigins(): array
    {
        $origins = [];
        foreach ($this->config->redirectUris as $redirectUri) {
            $origin = (string) (new Uri($redirectUri))->withPath('')->withQuery('')->withFragment('');
            $origins[$origin] = true;
        }
        return array_keys($origins);
    }

    private function browserError(string $message, int $status): ResponseInterface
    {
        return $this->html('<!doctype html><html><body><p>' . self::escape($message) . '</p></body></html>', $status);
    }

    private function redirect(string $uri, array $parameters, bool $clearCookie = false): ResponseInterface
    {
        $separator = str_contains($uri, '?') ? '&' : '?';
        $headers = ['Location' => $uri . $separator . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986), 'Cache-Control' => 'no-store'];
        if ($clearCookie) {
            $headers['Set-Cookie'] = self::COOKIE . '=; Path=' . $this->cookiePath . '; Max-Age=0; Secure; HttpOnly; SameSite=Lax';
        }
        return new Response(302, $headers);
    }

    private function cookie(string $handle): string
    {
        return self::COOKIE . '=' . rawurlencode($handle) . '; Path=' . $this->cookiePath . '; Max-Age=900; Secure; HttpOnly; SameSite=Lax';
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
