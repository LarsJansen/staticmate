<?php
declare(strict_types=1);

use StaticMate\App;
use StaticMate\OAuthConfig;
use StaticMate\OAuthStore;
use StaticMate\OAuthServer;
use StaticMate\Problem;
use Nyholm\Psr7\ServerRequest;

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/security-worker.php';

function oauthCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function oauthRejected(callable $action, string $fragment): void
{
    try {
        $action();
    } catch (Problem $problem) {
        oauthCheck(str_contains($problem->getMessage(), $fragment), $problem->getMessage());
        return;
    }
    throw new RuntimeException("Expected OAuth rejection containing: $fragment");
}

oauthCheck(class_exists(OAuthConfig::class), 'OAuthConfig must exist');
oauthCheck(OAuthConfig::fromSettings([], 'https://mate.example.test', '') === null, 'OAuth remains optional');
oauthCheck(OAuthConfig::fromSettings(['oauth' => null], 'https://mate.example.test', '') === null, 'Explicit null disables OAuth');

$hash = password_hash('correct horse battery staple', PASSWORD_DEFAULT);
$settings = ['oauth' => [
    'client_id' => 'staticmate-chatgpt-production',
    'redirect_uris' => [
        'https://chatgpt.com/connector_platform_oauth_redirect',
        'https://chatgpt.com/second-exact-callback',
    ],
    'owner_password_hash' => $hash,
    'read_scope' => 'staticmate:read',
    'write_scope' => 'staticmate:write',
]];

$root = OAuthConfig::fromSettings($settings, 'https://mate.example.test', '');
oauthCheck($root !== null && $root->issuer === 'https://mate.example.test', 'Root issuer is exact');
oauthCheck($root->resource === 'https://mate.example.test/mcp', 'Root resource is exact MCP URL');
oauthCheck($root->protectedResourceMetadataPath === '/.well-known/oauth-protected-resource/mcp', 'Root protected-resource path follows RFC 9728');
oauthCheck($root->authorizationServerMetadataPath === '/.well-known/oauth-authorization-server', 'Root authorization metadata path follows RFC 8414');
oauthCheck($root->authorizationEndpoint === 'https://mate.example.test/oauth/authorize', 'Root authorization endpoint');

$mounted = OAuthConfig::fromSettings($settings, 'https://site.example.test', '/_staticmate');
oauthCheck($mounted !== null && $mounted->issuer === 'https://site.example.test/_staticmate', 'Mounted issuer retains path');
oauthCheck($mounted->resource === 'https://site.example.test/_staticmate/mcp', 'Mounted resource retains path');
oauthCheck($mounted->protectedResourceMetadataPath === '/.well-known/oauth-protected-resource/_staticmate/mcp', 'Mounted RFC 9728 path');
oauthCheck($mounted->authorizationServerMetadataPath === '/.well-known/oauth-authorization-server/_staticmate', 'Mounted RFC 8414 path');
oauthCheck($mounted->tokenEndpoint === 'https://site.example.test/_staticmate/oauth/token', 'Mounted token endpoint');
oauthCheck($mounted->revocationEndpoint === 'https://site.example.test/_staticmate/oauth/revoke', 'Mounted revocation endpoint');
oauthCheck($mounted->allowsRedirect('https://chatgpt.com/connector_platform_oauth_redirect'), 'Registered redirect is accepted');
oauthCheck(!$mounted->allowsRedirect('https://chatgpt.com/connector_platform_oauth_redirect/'), 'Redirect comparison is exact');

foreach (['client_id', 'redirect_uris', 'owner_password_hash', 'read_scope', 'write_scope'] as $required) {
    $invalid = $settings;
    unset($invalid['oauth'][$required]);
    oauthRejected(fn () => OAuthConfig::fromSettings($invalid, 'https://mate.example.test', ''), $required);
}

foreach ([
    'http://chatgpt.com/callback',
    'https://user@chatgpt.com/callback',
    'https://chatgpt.com/callback#fragment',
    'https://example.com;script-src/callback',
    "https://example.com';script-src/callback",
    ' https://chatgpt.com/callback',
    "https://chatgpt.com/callback\r\nX-Injected: yes",
] as $redirect) {
    $invalid = $settings;
    $invalid['oauth']['redirect_uris'] = [$redirect];
    oauthRejected(fn () => OAuthConfig::fromSettings($invalid, 'https://mate.example.test', ''), 'redirect');
}

$sameScopes = $settings;
$sameScopes['oauth']['write_scope'] = 'staticmate:read';
oauthRejected(fn () => OAuthConfig::fromSettings($sameScopes, 'https://mate.example.test', ''), 'distinct');

echo "PASS OAuth configuration and URL derivation\n";

oauthCheck(class_exists(OAuthStore::class), 'OAuthStore must exist');
$now = 1_800_000_000;
$tmp = dirname(__DIR__) . '/.test-oauth-' . bin2hex(random_bytes(8));
$siteRoot = $tmp . '-site';
mkdir($tmp);
try {
    $store = new OAuthStore($tmp, static function () use (&$now): int { return $now; });
    $authorization = [
        'client_id' => $mounted->clientId,
        'redirect_uri' => $mounted->redirectUris[0],
        'resource' => $mounted->resource,
        'scopes' => [$mounted->readScope, $mounted->writeScope],
        'state' => 'client-state',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 43), true)), '+/', '-_'), '='),
    ];

    $session = $store->createSession($authorization, '192.0.2.1');
    oauthCheck(strlen($session['handle']) >= 43 && strlen($session['csrf']) >= 43, 'Session and CSRF values are opaque');
    oauthCheck($store->session($session['handle'])['authorization']['state'] === 'client-state', 'Authorization request is server-side');
    oauthCheck($store->verifyCsrf($session['handle'], $session['csrf']), 'Session CSRF verifies');
    oauthCheck(!$store->verifyCsrf($session['handle'], $session['csrf'] . 'x'), 'Wrong CSRF is rejected');
    $rotatedSession = $store->authenticateSession($session['handle']);
    oauthCheck($rotatedSession['handle'] !== $session['handle'] && $store->session($session['handle']) === null, 'Login rotates the session handle');
    oauthCheck($store->session($rotatedSession['handle'])['authenticated'] === true, 'Rotated session is authenticated');
    for ($attempt = 1; $attempt <= 5; ++$attempt) {
        oauthCheck($store->reserveLoginAttempt($rotatedSession['handle'], '192.0.2.10') === 0,
            'Password attempts within the limit are reserved');
    }
    oauthCheck($store->loginRetryAfter($rotatedSession['handle'], '192.0.2.10') > 0, 'Repeated login failures are throttled');
    $now += 901;
    oauthCheck($store->loginRetryAfter($rotatedSession['handle'], '192.0.2.10') === 0, 'Login throttle expires');

    $reservationNow = $now;
    $reservationRoot = "$tmp/login-reservations";
    mkdir($reservationRoot);
    $reservationStore = new OAuthStore($reservationRoot, static function () use (&$reservationNow): int { return $reservationNow; });
    $reservedSession = $reservationStore->createSession($authorization, '192.0.2.70');
    for ($attempt = 1; $attempt <= 5; ++$attempt) {
        oauthCheck($reservationStore->reserveLoginAttempt($reservedSession['handle'], '192.0.2.70') === 0,
            'Password attempt is reserved before verification');
    }
    oauthCheck($reservationStore->reserveLoginAttempt($reservedSession['handle'], '192.0.2.70') > 0,
        'Sixth in-flight attempt is rejected without waiting for failures to be recorded');
    $secondSession = $reservationStore->createSession($authorization, '192.0.2.70');
    oauthCheck($reservationStore->reserveLoginAttempt($secondSession['handle'], '192.0.2.70') > 0,
        'Opening a second session does not reset the per-peer attempt budget');
    $reservationNow += 901;
    $freshSession = $reservationStore->createSession($authorization, '192.0.2.70');
    oauthCheck($reservationStore->reserveLoginAttempt($freshSession['handle'], '192.0.2.70') === 0,
        'Password attempt budget resets after the throttle window');
    oauthCheck($reservationStore->reserveLoginAttempt($reservedSession['handle'], '192.0.2.70') === null,
        'Expired sessions cannot reserve an attempt');
    $parallelPeer = '192.0.2.71';
    $parallelSession = $reservationStore->createSession($authorization, $parallelPeer);
    $outcomes = runSecurityWorkers('reserve', [$reservationRoot, $parallelSession['handle'], $parallelPeer, $reservationNow], 8);
    oauthCheck(count(array_filter($outcomes, static fn ($retry): bool => $retry === 0)) === 5
        && count(array_filter($outcomes, static fn ($retry): bool => $retry === 900)) === 3,
        'Concurrent PHP processes share a five-attempt OAuth password budget');
    echo "PASS atomic OAuth password reservations across processes\n";

    $limitNow = $now;
    $peerLimitRoot = "$tmp/peer-limit";
    mkdir($peerLimitRoot);
    $peerLimitStore = new OAuthStore($peerLimitRoot, static function () use (&$limitNow): int { return $limitNow; });
    for ($attempt = 1; $attempt <= 20; ++$attempt) {
        oauthCheck($peerLimitStore->createSession($authorization, '192.0.2.50') !== null, "Authorization session $attempt is admitted within the peer limit");
    }
    oauthCheck($peerLimitStore->createSession($authorization, '192.0.2.50') === null, 'Anonymous authorization session creation is limited per peer');
    $limitNow += 901;
    oauthCheck($peerLimitStore->createSession($authorization, '192.0.2.50') !== null, 'Authorization session limit resets after the window');
    $peerState = json_decode(file_get_contents("$peerLimitRoot/oauth/state.json"), true, flags: JSON_THROW_ON_ERROR);
    oauthCheck(count($peerState['sessions']) === 1, 'Expired authorization sessions are pruned before admitting a new session');

    $globalLimitRoot = "$tmp/global-limit";
    mkdir($globalLimitRoot);
    $globalLimitStore = new OAuthStore($globalLimitRoot, static fn (): int => 1_900_000_000);
    for ($attempt = 1; $attempt <= 128; ++$attempt) {
        oauthCheck($globalLimitStore->createSession($authorization, "192.0.2.$attempt") !== null, "Authorization session $attempt is admitted within the global limit");
    }
    oauthCheck($globalLimitStore->createSession($authorization, '198.51.100.1') === null, 'Live authorization sessions have a global storage bound');

    $verifier = str_repeat('v', 43);
    $issued = $store->authorize($authorization);
    oauthCheck(strlen($issued['code']) >= 43 && preg_match('/^[a-f0-9]{32}$/D', $issued['grant_id']) === 1, 'Consent creates an opaque code and grant ID');
    $tokens = $store->exchangeCode($issued['code'], $mounted->clientId, $mounted->redirectUris[0], $mounted->resource, $verifier);
    oauthCheck($tokens['expires_in'] === 3600 && isset($tokens['access_token'], $tokens['refresh_token']), 'Code exchange issues access and refresh tokens');
    oauthRejected(fn () => $store->exchangeCode($issued['code'], $mounted->clientId, $mounted->redirectUris[0], $mounted->resource, $verifier), 'used');
    oauthCheck($store->validateAccessToken($tokens['access_token'], $mounted->clientId, $mounted->resource)['scopes'] === $authorization['scopes'], 'Access token retains exact bindings');

    $badPkce = $store->authorize($authorization);
    oauthRejected(fn () => $store->exchangeCode($badPkce['code'], $mounted->clientId, $mounted->redirectUris[0], $mounted->resource, str_repeat('x', 43)), 'PKCE');
    $wrongRedirect = $store->authorize($authorization);
    oauthRejected(fn () => $store->exchangeCode($wrongRedirect['code'], $mounted->clientId, 'https://chatgpt.com/wrong', $mounted->resource, $verifier), 'binding');
    $expiredCode = $store->authorize($authorization);
    $now += 300;
    oauthRejected(fn () => $store->exchangeCode($expiredCode['code'], $mounted->clientId, $mounted->redirectUris[0], $mounted->resource, $verifier), 'expired');

    $now -= 300;
    $revokedCode = $store->authorize($authorization);
    oauthCheck($store->revokeGrant($revokedCode['grant_id']), 'Authorization grant can be revoked before code exchange');
    oauthRejected(fn () => $store->exchangeCode($revokedCode['code'], $mounted->clientId, $mounted->redirectUris[0], $mounted->resource, $verifier), 'revoked');

    $readOnly = $authorization;
    $readOnly['scopes'] = [$mounted->readScope];
    $readGrant = $store->authorize($readOnly);
    $readTokens = $store->exchangeCode($readGrant['code'], $mounted->clientId, $mounted->redirectUris[0], $mounted->resource, $verifier);
    oauthRejected(fn () => $store->refresh($readTokens['refresh_token'], $mounted->clientId, $mounted->resource, [$mounted->readScope, $mounted->writeScope]), 'scope');
    $refreshExpiryGrant = $store->authorize($readOnly);
    $refreshExpiryTokens = $store->exchangeCode($refreshExpiryGrant['code'], $mounted->clientId, $mounted->redirectUris[0], $mounted->resource, $verifier);
    $now += 7_776_000;
    oauthRejected(fn () => $store->refresh($refreshExpiryTokens['refresh_token'], $mounted->clientId, $mounted->resource), 'expired');
    $now -= 7_776_000;
    $rotated = $store->refresh($tokens['refresh_token'], $mounted->clientId, $mounted->resource, [$mounted->readScope]);
    oauthCheck($rotated['refresh_token'] !== $tokens['refresh_token'] && $rotated['scope'] === $mounted->readScope, 'Refresh rotates and may narrow scopes');
    oauthRejected(fn () => $store->refresh($tokens['refresh_token'], $mounted->clientId, $mounted->resource), 'replay');
    oauthCheck($store->validateAccessToken($rotated['access_token'], $mounted->clientId, $mounted->resource) === null, 'Refresh replay revokes the token family');

    $active = $store->authorize($readOnly);
    $activeTokens = $store->exchangeCode($active['code'], $mounted->clientId, $mounted->redirectUris[0], $mounted->resource, $verifier);
    $store->revokeToken($activeTokens['access_token']);
    oauthCheck($store->validateAccessToken($activeTokens['access_token'], $mounted->clientId, $mounted->resource) === null, 'Access-token revocation is enforced');
    $expiring = $store->authorize($readOnly);
    $expiringTokens = $store->exchangeCode($expiring['code'], $mounted->clientId, $mounted->redirectUris[0], $mounted->resource, $verifier);
    $now += 3600;
    oauthCheck($store->validateAccessToken($expiringTokens['access_token'], $mounted->clientId, $mounted->resource) === null, 'Access-token expiry is enforced');
    $now -= 3600;
    oauthCheck($store->revokeGrant($expiring['grant_id']), 'Administrative grant revocation succeeds');

    $concurrentGrant = $store->authorize($readOnly);
    $concurrentTokens = $store->exchangeCode($concurrentGrant['code'], $mounted->clientId, $mounted->redirectUris[0], $mounted->resource, $verifier);
    $workers = [];
    for ($worker = 0; $worker < 2; ++$worker) {
        $output = "$tmp/worker-$worker.json";
        $command = [PHP_BINARY, __DIR__ . '/oauth-worker.php', $tmp, $concurrentTokens['refresh_token'], $mounted->clientId, $mounted->resource, $output];
        $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        oauthCheck(is_resource($process), 'Concurrent refresh worker starts');
        fclose($pipes[0]);
        $workers[] = [$process, $pipes, $output];
    }
    $outcomes = [];
    foreach ($workers as [$process, $pipes, $output]) {
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        oauthCheck(proc_close($process) === 0, 'Concurrent refresh worker exits cleanly');
        $outcomes[] = json_decode(file_get_contents($output), true, flags: JSON_THROW_ON_ERROR);
    }
    oauthCheck(count(array_filter($outcomes, fn (array $result): bool => $result['ok'])) === 1, 'Only one concurrent refresh succeeds');
    oauthCheck(count(array_filter($outcomes, fn (array $result): bool => !$result['ok'] && str_contains($result['error'], 'replay'))) === 1, 'Competing refresh is detected as replay');
    $successful = current(array_filter($outcomes, fn (array $result): bool => $result['ok']));
    oauthCheck($store->validateAccessToken($successful['access_token'], $mounted->clientId, $mounted->resource) === null, 'Concurrent replay revokes the successful descendant');

    $pruneStart = $now;
    $pruneGrant = $store->authorize($readOnly);
    $pruneTokens = $store->exchangeCode($pruneGrant['code'], $mounted->clientId, $mounted->redirectUris[0], $mounted->resource, $verifier);
    $now += 7_200;
    $pruneRotated = $store->refresh($pruneTokens['refresh_token'], $mounted->clientId, $mounted->resource);
    $pruneState = json_decode(file_get_contents("$tmp/oauth/state.json"), true, flags: JSON_THROW_ON_ERROR);
    oauthCheck(isset($pruneState['refresh_tokens'][hash('sha256', $pruneTokens['refresh_token'])]),
        'Unexpired rotated refresh-token history is retained for replay detection');
    $obsoleteCode = $store->authorize($readOnly);
    $now = $pruneStart + 7_779_601;
    oauthCheck($store->createSession($authorization, '192.0.2.90') !== null, 'A mutation triggers OAuth state pruning');
    $pruneState = json_decode(file_get_contents("$tmp/oauth/state.json"), true, flags: JSON_THROW_ON_ERROR);
    oauthCheck(!isset($pruneState['refresh_tokens'][hash('sha256', $pruneTokens['refresh_token'])])
        && isset($pruneState['refresh_tokens'][hash('sha256', $pruneRotated['refresh_token'])]),
        'Expired rotated refresh history is pruned while its unexpired descendant remains');
    oauthCheck(!isset($pruneState['access_tokens'][hash('sha256', $pruneTokens['access_token'])])
        && !isset($pruneState['codes'][hash('sha256', $obsoleteCode['code'])]),
        'Expired access tokens and authorization codes are pruned');
    oauthCheck(isset($pruneState['grants'][$pruneGrant['grant_id']]), 'Grant metadata survives credential pruning');
    $now = $pruneStart;

    $state = file_get_contents("$tmp/oauth/state.json");
    foreach ([$session['handle'], $session['csrf'], $issued['code'], $tokens['access_token'], $tokens['refresh_token']] as $secret) {
        oauthCheck(!str_contains($state, $secret), 'Raw OAuth credentials are never persisted');
    }
    oauthCheck((fileperms("$tmp/oauth/state.json") & 0777) === 0600 || PHP_OS_FAMILY === 'Windows', 'OAuth state is private');
    oauthCheck(count($store->listGrants()) >= 4, 'Grant metadata can be listed without credentials');
    echo "PASS locked OAuth storage and token rotation\n";

    oauthCheck(class_exists(OAuthServer::class), 'OAuthServer must exist');
    $server = new OAuthServer($mounted, $store);
    $send = static function (string $method, string $url, string $body = '', array $cookies = [], array $headers = []) use ($server) {
        $request = new ServerRequest($method, $url, $headers + ['Content-Type' => 'application/x-www-form-urlencoded'], $body, '1.1', ['REMOTE_ADDR' => '192.0.2.44']);
        return $server->handle($request->withCookieParams($cookies));
    };
    $oversizedQuery = str_repeat('a', 8_193);
    $oversizedAuthorization = $send('GET', $mounted->authorizationEndpoint . '?' . $oversizedQuery);
    oauthCheck($oversizedAuthorization->getStatusCode() === 400, 'Oversized OAuth authorization parameters are rejected');
    $tooManyFields = [];
    for ($field = 0; $field < 17; ++$field) {
        $tooManyFields["field$field"] = 'x';
    }
    oauthCheck($send('GET', $mounted->authorizationEndpoint . '?' . http_build_query($tooManyFields))->getStatusCode() === 400,
        'OAuth requests with too many parameters are rejected');
    $protected = $send('GET', 'https://site.example.test' . $mounted->protectedResourceMetadataPath);
    $protectedJson = json_decode((string) $protected->getBody(), true, flags: JSON_THROW_ON_ERROR);
    oauthCheck($protected->getStatusCode() === 200 && $protectedJson['resource'] === $mounted->resource
        && $protectedJson['authorization_servers'] === [$mounted->issuer]
        && $protectedJson['scopes_supported'] === [$mounted->readScope, $mounted->writeScope], 'RFC 9728 metadata is exact');
    $metadata = $send('GET', 'https://site.example.test' . $mounted->authorizationServerMetadataPath);
    $metadataJson = json_decode((string) $metadata->getBody(), true, flags: JSON_THROW_ON_ERROR);
    oauthCheck($metadataJson['issuer'] === $mounted->issuer && $metadataJson['code_challenge_methods_supported'] === ['S256']
        && $metadataJson['token_endpoint_auth_methods_supported'] === ['none']
        && $metadataJson['authorization_response_iss_parameter_supported'] === true
        && !isset($metadataJson['registration_endpoint'], $metadataJson['client_id_metadata_document_supported']), 'RFC 8414 advertises only implemented behavior');
    oauthCheck($metadata->getHeaderLine('Cache-Control') === 'no-store', 'Discovery is not cached');
    oauthCheck($send('POST', 'https://site.example.test' . $mounted->protectedResourceMetadataPath)->getStatusCode() === 405
        && $send('POST', 'https://site.example.test' . $mounted->authorizationServerMetadataPath)->getStatusCode() === 405,
        'OAuth metadata endpoints accept only GET');

    $authorizeQuery = http_build_query([
        'response_type' => 'code', 'client_id' => $mounted->clientId, 'redirect_uri' => $mounted->redirectUris[0],
        'resource' => $mounted->resource, 'scope' => $mounted->readScope . ' ' . $mounted->writeScope,
        'state' => 'chatgpt-state', 'code_challenge' => $authorization['code_challenge'], 'code_challenge_method' => 'S256',
    ], '', '&', PHP_QUERY_RFC3986);
    $endpointLimitRoot = "$tmp/endpoint-limit";
    mkdir($endpointLimitRoot);
    $endpointLimitServer = new OAuthServer($mounted, new OAuthStore($endpointLimitRoot));
    $endpointLimitRequest = static function () use ($endpointLimitServer, $mounted, $authorizeQuery) {
        return $endpointLimitServer->handle(new ServerRequest('GET', $mounted->authorizationEndpoint . '?' . $authorizeQuery,
            serverParams: ['REMOTE_ADDR' => '198.51.100.44']));
    };
    for ($attempt = 1; $attempt <= 20; ++$attempt) {
        oauthCheck($endpointLimitRequest()->getStatusCode() === 200, "Authorization endpoint admits session $attempt within its limit");
    }
    $limitedAuthorization = $endpointLimitRequest();
    oauthCheck($limitedAuthorization->getStatusCode() === 429 && (int) $limitedAuthorization->getHeaderLine('Retry-After') > 0,
        'Authorization endpoint rate-limits excessive anonymous session creation');
    $badRedirectQuery = str_replace(rawurlencode($mounted->redirectUris[0]), rawurlencode('https://chatgpt.com/wrong'), $authorizeQuery);
    oauthCheck($send('GET', $mounted->authorizationEndpoint . '?' . $badRedirectQuery)->getStatusCode() === 400, 'Unregistered redirect is rejected without redirecting');
    oauthCheck($send('GET', $mounted->authorizationEndpoint . '?' . $authorizeQuery . '&client_id=' . rawurlencode($mounted->clientId))->getStatusCode() === 400,
        'Repeated authorization parameters are rejected');
    $badResourceQuery = str_replace(rawurlencode($mounted->resource), rawurlencode($mounted->resource . '/other'), $authorizeQuery);
    oauthCheck($send('GET', $mounted->authorizationEndpoint . '?' . $badResourceQuery)->getStatusCode() === 302, 'Validated callback receives resource error');

    $login = $send('GET', $mounted->authorizationEndpoint . '?' . $authorizeQuery);
    oauthCheck($login->getStatusCode() === 200 && str_contains((string) $login->getBody(), 'Authorize ChatGPT'), 'Valid request renders owner login');
    $loginCsp = $login->getHeaderLine('Content-Security-Policy');
    oauthCheck($loginCsp === "default-src 'none'; form-action 'self' https://chatgpt.com; frame-ancestors 'none'; base-uri 'none'"
        && !str_contains($loginCsp, 'unregistered.example') && substr_count($loginCsp, 'https://chatgpt.com') === 1,
        'Authorization CSP permits only deduplicated configured callback origins and retains other restrictions');
    oauthCheck(str_contains((string) $login->getBody(), '<form method="post" action="/_staticmate/oauth/authorize">'),
        'Owner login posts explicitly to the same-origin authorization path without its query');
    oauthCheck(str_contains($login->getHeaderLine('Set-Cookie'), 'Secure') && str_contains($login->getHeaderLine('Set-Cookie'), 'HttpOnly')
        && str_contains($login->getHeaderLine('Set-Cookie'), 'SameSite=Lax') && str_contains($login->getHeaderLine('X-Robots-Tag'), 'noindex'), 'Owner session cookie and page headers are hardened');
    preg_match('/StaticMateOAuth=([^;]+)/', $login->getHeaderLine('Set-Cookie'), $cookieMatch);
    preg_match('/name="csrf" value="([^"]+)"/', (string) $login->getBody(), $csrfMatch);
    $loginCookie = rawurldecode($cookieMatch[1]);
    $loginCsrf = html_entity_decode($csrfMatch[1], ENT_QUOTES, 'UTF-8');
    $wrongCsrf = $send('POST', $mounted->authorizationEndpoint, http_build_query(['action' => 'login', 'csrf' => 'wrong', 'password' => 'correct horse battery staple']), ['StaticMateOAuth' => $loginCookie]);
    oauthCheck($wrongCsrf->getStatusCode() === 400, 'Login CSRF is rejected');
    $badPassword = $send('POST', $mounted->authorizationEndpoint, http_build_query(['action' => 'login', 'csrf' => $loginCsrf, 'password' => 'wrong']), ['StaticMateOAuth' => $loginCookie]);
    oauthCheck($badPassword->getStatusCode() === 401 && !str_contains((string) $badPassword->getBody(), 'wrong'), 'Owner password failure is generic');
    $consent = $send('POST', $mounted->authorizationEndpoint, http_build_query(['action' => 'login', 'csrf' => $loginCsrf, 'password' => 'correct horse battery staple']), ['StaticMateOAuth' => $loginCookie]);
    oauthCheck($consent->getStatusCode() === 200 && str_contains((string) $consent->getBody(), 'Allow access'), 'Successful owner authentication renders consent');
    oauthCheck($consent->getHeaderLine('Content-Security-Policy') === $loginCsp
        && str_contains((string) $consent->getBody(), '<form method="post" action="/_staticmate/oauth/authorize">'),
        'Consent retains the callback-aware CSP and explicit same-origin form action');
    preg_match('/StaticMateOAuth=([^;]+)/', $consent->getHeaderLine('Set-Cookie'), $rotatedCookieMatch);
    preg_match('/name="csrf" value="([^"]+)"/', (string) $consent->getBody(), $consentCsrfMatch);
    $consentCookie = rawurldecode($rotatedCookieMatch[1]);
    $consentCsrf = html_entity_decode($consentCsrfMatch[1], ENT_QUOTES, 'UTF-8');
    oauthCheck($consentCookie !== $loginCookie, 'Authentication rotates the browser session');
    oauthCheck($send('POST', $mounted->authorizationEndpoint, http_build_query(['action' => 'allow', 'csrf' => 'wrong']), ['StaticMateOAuth' => $consentCookie])->getStatusCode() === 400, 'Consent CSRF is rejected');
    $allowed = $send('POST', $mounted->authorizationEndpoint, http_build_query(['action' => 'allow', 'csrf' => $consentCsrf]), ['StaticMateOAuth' => $consentCookie]);
    parse_str((string) parse_url($allowed->getHeaderLine('Location'), PHP_URL_QUERY), $callback);
    oauthCheck($allowed->getStatusCode() === 302 && isset($callback['code']) && $callback['state'] === 'chatgpt-state'
        && $callback['iss'] === $mounted->issuer, 'Explicit consent redirects with code, state, and exact issuer');
    oauthCheck($send('POST', $mounted->authorizationEndpoint, http_build_query(['action' => 'allow', 'csrf' => $consentCsrf]), ['StaticMateOAuth' => $consentCookie])->getStatusCode() === 400, 'Consumed consent session cannot be reused');

    echo "PASS OAuth discovery, owner login, consent, and CSRF\n";

    $tokenForm = static function (array $form, array $headers = []) use ($send, $mounted) {
        return $send('POST', $mounted->tokenEndpoint, http_build_query($form, '', '&', PHP_QUERY_RFC3986), [], $headers);
    };
    $oversizedToken = $send('POST', $mounted->tokenEndpoint, 'padding=' . str_repeat('a', 8_193));
    oauthCheck($oversizedToken->getStatusCode() === 400
        && json_decode((string) $oversizedToken->getBody(), true)['error'] === 'invalid_request', 'Oversized OAuth forms are rejected');
    $codeGrant = $store->authorize($authorization);
    $exchangeForm = [
        'grant_type' => 'authorization_code', 'code' => $codeGrant['code'], 'client_id' => $mounted->clientId,
        'redirect_uri' => $mounted->redirectUris[0], 'resource' => $mounted->resource, 'code_verifier' => $verifier,
    ];
    oauthCheck($tokenForm($exchangeForm, ['Content-Type' => 'application/json'])->getStatusCode() === 400, 'Token endpoint requires form encoding');
    $duplicateClientBody = http_build_query($exchangeForm, '', '&', PHP_QUERY_RFC3986) . '&client_id=' . rawurlencode($mounted->clientId);
    $duplicateClient = $send('POST', $mounted->tokenEndpoint, $duplicateClientBody);
    oauthCheck($duplicateClient->getStatusCode() === 400
        && json_decode((string) $duplicateClient->getBody(), true)['error'] === 'invalid_request', 'Repeated token parameters are rejected');
    oauthCheck($tokenForm($exchangeForm + ['client_secret' => 'forbidden'])->getStatusCode() === 400, 'Public client rejects client secrets');
    $basicRejected = $tokenForm($exchangeForm, ['Authorization' => 'Basic Zm9vOmJhcg==']);
    oauthCheck($basicRejected->getStatusCode() === 401 && str_starts_with($basicRejected->getHeaderLine('WWW-Authenticate'), 'Basic '),
        'HTTP client authentication failure returns the matching challenge');
    $unknownClient = $exchangeForm;
    $unknownClient['client_id'] = 'unknown-client';
    oauthCheck($tokenForm($unknownClient)->getStatusCode() === 400, 'Unknown public client uses the OAuth error status');
    $tokenResponse = $tokenForm($exchangeForm);
    $tokenJson = json_decode((string) $tokenResponse->getBody(), true, flags: JSON_THROW_ON_ERROR);
    oauthCheck($tokenResponse->getStatusCode() === 200 && $tokenJson['token_type'] === 'Bearer' && $tokenJson['expires_in'] === 3600
        && isset($tokenJson['access_token'], $tokenJson['refresh_token']), 'Token endpoint exchanges a valid S256 code');
    $reusedResponse = $tokenForm($exchangeForm);
    oauthCheck($reusedResponse->getStatusCode() === 400 && json_decode((string) $reusedResponse->getBody(), true)['error'] === 'invalid_grant', 'Reused code is rejected');

    $pkceGrant = $store->authorize($authorization);
    $pkceForm = $exchangeForm;
    $pkceForm['code'] = $pkceGrant['code'];
    $pkceForm['code_verifier'] = str_repeat('x', 43);
    oauthCheck(json_decode((string) $tokenForm($pkceForm)->getBody(), true)['error'] === 'invalid_grant', 'Invalid PKCE verifier is rejected');
    $resourceGrant = $store->authorize($authorization);
    $resourceForm = $exchangeForm;
    $resourceForm['code'] = $resourceGrant['code'];
    $resourceForm['resource'] .= '/wrong';
    oauthCheck(json_decode((string) $tokenForm($resourceForm)->getBody(), true)['error'] === 'invalid_target', 'Mismatched token resource is rejected');

    $refreshForm = ['grant_type' => 'refresh_token', 'refresh_token' => $tokenJson['refresh_token'],
        'client_id' => $mounted->clientId, 'resource' => $mounted->resource, 'scope' => $mounted->readScope];
    $refreshResponse = $tokenForm($refreshForm);
    $refreshJson = json_decode((string) $refreshResponse->getBody(), true, flags: JSON_THROW_ON_ERROR);
    oauthCheck($refreshResponse->getStatusCode() === 200 && $refreshJson['refresh_token'] !== $tokenJson['refresh_token']
        && $refreshJson['scope'] === $mounted->readScope, 'Token endpoint rotates and narrows refresh tokens');
    oauthCheck(json_decode((string) $tokenForm($refreshForm)->getBody(), true)['error'] === 'invalid_grant', 'Refresh replay is rejected');
    oauthCheck($store->validateAccessToken($refreshJson['access_token'], $mounted->clientId, $mounted->resource) === null, 'Refresh replay revokes the endpoint-issued family');

    $revokeGrant = $store->authorize($readOnly);
    $revokeTokens = $store->exchangeCode($revokeGrant['code'], $mounted->clientId, $mounted->redirectUris[0], $mounted->resource, $verifier);
    $revoke = $send('POST', $mounted->revocationEndpoint, http_build_query(['token' => $revokeTokens['access_token'], 'client_id' => $mounted->clientId]));
    oauthCheck($revoke->getStatusCode() === 200 && $store->validateAccessToken($revokeTokens['access_token'], $mounted->clientId, $mounted->resource) === null, 'Revocation endpoint invalidates access tokens');
    oauthCheck($send('POST', $mounted->revocationEndpoint, http_build_query(['token' => 'unknown-token', 'client_id' => $mounted->clientId]))->getStatusCode() === 200, 'Unknown token revocation is idempotent');
    echo "PASS OAuth token exchange, refresh, replay, and revocation endpoints\n";

    mkdir($siteRoot);
    $staticToken = str_repeat('c', 64);
    $app = new StaticMate\App([
        'site_root' => $siteRoot, 'state_dir' => $tmp,
        'site_url' => 'https://site.example.test', 'service_url' => 'https://site.example.test', 'service_path_prefix' => '/_staticmate',
        'mcp_token' => $staticToken, 'oauth' => $settings['oauth'],
    ]);
    $mcp = static function (string $bearer, string $method, ?array $params = null) use ($app, $mounted) {
        $body = ['jsonrpc' => '2.0', 'id' => 91, 'method' => $method];
        if ($params !== null) {
            $body['params'] = $params;
        }
        return $app->handle(new ServerRequest('POST', $mounted->resource, [
            'Authorization' => $bearer === '' ? '' : 'Bearer ' . $bearer,
            'Accept' => 'application/json, text/event-stream', 'Content-Type' => 'application/json',
            'MCP-Protocol-Version' => '2025-11-25',
        ], json_encode($body, JSON_THROW_ON_ERROR)));
    };
    $mcpRaw = static function (string $bearer, array $body) use ($app, $mounted) {
        return $app->handle(new ServerRequest('POST', $mounted->resource, [
            'Authorization' => 'Bearer ' . $bearer,
            'Accept' => 'application/json, text/event-stream', 'Content-Type' => 'application/json',
            'MCP-Protocol-Version' => '2025-03-26',
        ], json_encode($body, JSON_THROW_ON_ERROR)));
    };
    $challenge = $mcp('', 'tools/list');
    oauthCheck($challenge->getStatusCode() === 401 && str_contains($challenge->getHeaderLine('WWW-Authenticate'), 'resource_metadata="' . $mounted->protectedResourceMetadataUrl . '"')
        && str_contains($challenge->getHeaderLine('WWW-Authenticate'), 'scope="' . $mounted->readScope . '"'), 'MCP challenge advertises OAuth discovery and read scope');
    $unknownChallenge = $mcp(str_repeat('z', 43), 'tools/list');
    oauthCheck($unknownChallenge->getStatusCode() === 401
        && str_contains($unknownChallenge->getHeaderLine('WWW-Authenticate'), 'error="invalid_token"')
        && str_contains($unknownChallenge->getHeaderLine('WWW-Authenticate'), 'error_description="The OAuth access token is invalid, expired, or revoked"'),
        'Unknown OAuth access token receives an invalid_token challenge');
    oauthCheck($mcp($staticToken, 'tools/list')->getStatusCode() === 200, 'Existing static bearer remains compatible');

    $invalidGrant = $store->authorize($readOnly);
    $invalidTokens = $store->exchangeCode($invalidGrant['code'], $mounted->clientId, $mounted->redirectUris[0], $mounted->resource, $verifier);
    $store->revokeToken($invalidTokens['access_token']);
    oauthCheck(str_contains($mcp($invalidTokens['access_token'], 'tools/list')->getHeaderLine('WWW-Authenticate'), 'error="invalid_token"'),
        'Revoked OAuth access token receives an invalid_token challenge');
    $expiredGrant = $store->authorize($readOnly);
    $expiredTokens = $store->exchangeCode($expiredGrant['code'], $mounted->clientId, $mounted->redirectUris[0], $mounted->resource, $verifier);
    $persisted = json_decode(file_get_contents("$tmp/oauth/state.json"), true, flags: JSON_THROW_ON_ERROR);
    $persisted['access_tokens'][hash('sha256', $expiredTokens['access_token'])]['expires_at'] = time() - 1;
    file_put_contents("$tmp/oauth/state.json", json_encode($persisted, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    oauthCheck(str_contains($mcp($expiredTokens['access_token'], 'tools/list')->getHeaderLine('WWW-Authenticate'), 'error="invalid_token"'),
        'Expired OAuth access token receives an invalid_token challenge');

    $appReadGrant = $store->authorize($readOnly);
    $appReadTokens = $store->exchangeCode($appReadGrant['code'], $mounted->clientId, $mounted->redirectUris[0], $mounted->resource, $verifier);
    $listResponse = $mcp($appReadTokens['access_token'], 'tools/list');
    $listJson = json_decode((string) $listResponse->getBody(), true, flags: JSON_THROW_ON_ERROR);
    $toolDefinitions = array_column($listJson['result']['tools'], null, 'name');
    oauthCheck($listResponse->getStatusCode() === 200 && count($toolDefinitions) === 11
        && !isset($toolDefinitions['configure_site'], $toolDefinitions['publish'], $toolDefinitions['rollback'])
        && isset($toolDefinitions['request_publication'], $toolDefinitions['request_rollback'], $toolDefinitions['get_request_status']),
        'OAuth tool discovery exposes requests but no direct configuration or publication');
    oauthCheck(($toolDefinitions['inspect_site']['annotations']['readOnlyHint'] ?? false) === true
        && ($toolDefinitions['inspect_site']['annotations']['destructiveHint'] ?? true) === false, 'Read tools carry safe MCP annotations');
    oauthCheck(($toolDefinitions['inspect_site']['securitySchemes'][0]['scopes'] ?? null) === [$mounted->readScope]
        && ($toolDefinitions['inspect_site']['_meta']['securitySchemes'] ?? null) === $toolDefinitions['inspect_site']['securitySchemes'],
        'Serialized read tool advertises standard and compatibility OAuth security schemes');
    oauthCheck(($toolDefinitions['request_publication']['securitySchemes'][0]['scopes'] ?? null) === [$mounted->readScope, $mounted->writeScope]
        && ($toolDefinitions['request_publication']['_meta']['securitySchemes'] ?? null) === $toolDefinitions['request_publication']['securitySchemes']
        && ($toolDefinitions['request_publication']['annotations']['destructiveHint'] ?? true) === false,
        'Preparing an immutable publication advertises write scope without direct destruction');
    oauthCheck(($toolDefinitions['upload_image']['_meta']['openai/fileParams'] ?? null) === ['file']
        && ($toolDefinitions['upload_image']['_meta']['securitySchemes'] ?? null) === $toolDefinitions['upload_image']['securitySchemes']
        && ($toolDefinitions['upload_image']['securitySchemes'][0]['scopes'] ?? null) === [$mounted->readScope, $mounted->writeScope],
        'File input metadata is preserved alongside OAuth security metadata');
    oauthCheck($mcp($appReadTokens['access_token'], 'tools/call', ['name' => 'inspect_site', 'arguments' => (object) []])->getStatusCode() === 200, 'Read-only grant can call read tools');
    $writeArguments = [
        'edit_article' => ['articlePath' => 'articles/existing.html'],
        'create_preview' => ['articlePath' => 'step-up.html', 'html' => '<!doctype html><html><head><title>Step up</title></head><body></body></html>'],
        'update_preview' => ['id' => 'step-up', 'html' => '<!doctype html><html><head><title>Step up</title></head><body></body></html>'],
        'request_publication' => ['id' => 'step-up', 'revision' => str_repeat('a', 64), 'imageIds' => []],
        'request_rollback' => ['publicationId' => 'step-up'],
        'upload_image' => ['id' => 'step-up', 'base64' => 'AA=='],
        'list_images' => ['id' => 'step-up'],
        'remove_image' => ['id' => 'step-up', 'imageId' => str_repeat('a', 32)],
    ];
    foreach ($writeArguments as $writeTool => $arguments) {
        $denied = $mcp($appReadTokens['access_token'], 'tools/call', ['name' => $writeTool, 'arguments' => $arguments]);
        $deniedJson = json_decode((string) $denied->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $toolChallenges = $deniedJson['result']['_meta']['mcp/www_authenticate'] ?? [];
        oauthCheck($denied->getStatusCode() === 200 && ($deniedJson['result']['isError'] ?? false) === true
            && count($toolChallenges) === 1 && str_contains($toolChallenges[0], 'error="insufficient_scope"')
            && str_contains($toolChallenges[0], 'scope="' . $mounted->readScope . ' ' . $mounted->writeScope . '"')
            && str_contains($toolChallenges[0], 'error_description="Additional OAuth scope required"'),
            "Read-only grant receives a complete tool-level step-up challenge for $writeTool");
    }
    $batchDenied = $mcpRaw($appReadTokens['access_token'], [[
        'jsonrpc' => '2.0', 'id' => 92, 'method' => 'tools/call',
        'params' => ['name' => 'create_preview', 'arguments' => ['articlePath' => 'batch.html',
            'html' => '<!doctype html><html><head><title>Batch</title></head><body></body></html>']],
    ]]);
    $batchJson = json_decode((string) $batchDenied->getBody(), true, flags: JSON_THROW_ON_ERROR);
    oauthCheck($batchDenied->getStatusCode() === 400 && ($batchJson['error']['code'] ?? null) === -32600,
        'MCP batches are rejected before a read-only grant can invoke a write tool');
    oauthCheck(!is_file("$tmp/site.json"), 'Denied OAuth write calls produce no state change');

    $escalation = $tokenForm([
        'grant_type' => 'refresh_token', 'refresh_token' => $appReadTokens['refresh_token'],
        'client_id' => $mounted->clientId, 'resource' => $mounted->resource,
        'scope' => $mounted->readScope . ' ' . $mounted->writeScope,
    ]);
    oauthCheck($escalation->getStatusCode() === 400 && json_decode((string) $escalation->getBody(), true)['error'] === 'invalid_grant',
        'Read-only refresh token cannot escalate to write scope');

    if (PHP_OS_FAMILY !== 'Windows') {
        $log = "$tmp/image-upload-diagnostic.log";
        touch($log);
        chmod($log, 0600);
        $uploadGrant = $store->authorize($authorization);
        $writer = $store->exchangeCode($uploadGrant['code'], $mounted->clientId, $mounted->redirectUris[0],
            $mounted->resource, $verifier)['access_token'];
        $readToken = $appReadTokens['access_token'];
        $probeSettings = [
            'site_root' => $siteRoot, 'state_dir' => $tmp, 'site_url' => 'https://site.example.test',
            'service_url' => 'https://site.example.test', 'service_path_prefix' => '/_staticmate',
            'mcp_token' => $staticToken, 'oauth' => $settings['oauth'],
            'image_download_hosts' => ['files.example.test'],
        ];
        $probe = static function (App $probeApp, string $bearer, array $args, string $tool = 'upload_image') use ($mounted) {
            return $probeApp->handle(new ServerRequest('POST', $mounted->resource, [
                'Authorization' => 'Bearer ' . $bearer,
                'Accept' => 'application/json, text/event-stream',
                'Content-Type' => 'application/json',
                'MCP-Protocol-Version' => '2025-11-25',
            ], json_encode(['jsonrpc' => '2.0', 'id' => 8, 'method' => 'tools/call',
                'params' => ['name' => $tool, 'arguments' => (object) $args]], JSON_THROW_ON_ERROR)));
        };
        $signed = 'https://delivery.example.test/private-path?signature=PRIVATE_SIGNATURE&token=PRIVATE_TOKEN';
        $details = ['id' => 'private-preview-id', 'file' => ['download_url' => $signed,
            'file_id' => 'private-file-id', 'file_name' => 'private-name.png', 'mime_type' => 'private-mime-hint']];
        foreach ([[], ['image_upload_diagnostics_until' => time() - 1],
            ['image_upload_diagnostics_until' => time() + 900]] as $inactive) {
            $probe(new App($probeSettings + $inactive), $writer, $details);
        }
        $diagnosticApp = new App($probeSettings + ['image_upload_diagnostics_until' => time() + 300]);
        foreach ([$readToken, $staticToken, 'invalid-bearer'] as $otherToken) {
            $probe($diagnosticApp, $otherToken, $details);
        }
        $probe($diagnosticApp, $writer, [], 'inspect_site');
        oauthCheck(file_get_contents($log) === '', 'Only the selected OAuth write tool in an active diagnostic window logs');
        chmod($log, 0644);
        $probe($diagnosticApp, $writer, $details);
        oauthCheck(file_get_contents($log) === '', 'Diagnostic refuses a log readable by other users');
        chmod($log, 0600);
        $failedUpload = $probe($diagnosticApp, $writer, $details);
        oauthCheck(str_contains((string) $failedUpload->getBody(), 'Invalid image download URL. Use an allowed HTTPS host.'),
            'Diagnostic preserves the consumer-facing URL rejection');
        $probe($diagnosticApp, $writer, ['id' => 'private-preview-id', 'file' => $signed]);
        $probe($diagnosticApp, $writer, ['id' => 'private-preview-id', 'file' => 'sediment://private-opaque-reference']);
        $probe($diagnosticApp, $writer, ['id' => 'private-preview-id', 'file' => ['file_id' => 'private-file-id',
            'url' => 'http://person:private-userinfo@delivery.example.test/private-path?signature=PRIVATE_SIGNATURE']]);
        $probe($diagnosticApp, $writer, ['id' => 'private-preview-id', 'file' => ['download_url' =>
            'https://files.example.test/private-path#private-fragment', 'file_id' => 'private-file-id']]);
        $probe($diagnosticApp, $writer, ['id' => 'private-preview-id', 'base64' => 'U0VDUkVUX0JZVEVT']);
        $logText = file_get_contents($log);
        $lines = array_map(static fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            explode("\n", trim($logText)));
        oauthCheck(count($lines) === 6, 'A diagnostic entry is emitted once for each scope-authorized upload invocation');
        oauthCheck($lines[0]['file_type'] === 'object' && $lines[0]['file_shape'] === 'attachment_object'
            && $lines[0]['file_id_type'] === 'string' && $lines[0]['url_scheme'] === 'https'
            && $lines[0]['url_hostname'] === 'delivery.example.test' && $lines[0]['rejection'] === 'hostname_not_allowlisted',
            'Rejected attachment reports the exact URL admission reason');
        oauthCheck($lines[1]['file_shape'] === 'url_string' && $lines[1]['rejection'] === 'mcp_argument_schema'
            && in_array(['field' => '/file', 'rule' => 'type'], $lines[1]['schema_conditions'], true),
            'String input is classified before SDK rejection');
        oauthCheck($lines[2]['file_shape'] === 'opaque_reference_string' && $lines[2]['url_scheme'] === 'sediment'
            && $lines[2]['url_hostname'] === null, 'Opaque reference cannot appear in hostname logs');
        oauthCheck($lines[3]['candidate_field'] === 'url' && $lines[3]['download_url_type'] === 'missing'
            && $lines[3]['url_scheme'] === 'http' && $lines[3]['url_hostname'] === 'delivery.example.test'
            && $lines[3]['rejection'] === 'mcp_argument_schema', 'Unexpected URL field is diagnosed without accepting it');
        oauthCheck($lines[4]['rejection'] === 'fragment_present' && $lines[5]['base64_type'] === 'string',
            'Fragment and Base64 input are distinguishable');
        foreach (['private-path', 'PRIVATE_SIGNATURE', 'PRIVATE_TOKEN', 'private-file-id', 'private-name.png',
            'private-mime-hint', 'private-opaque-reference', 'private-userinfo', 'private-preview-id', 'private-fragment',
            'U0VDUkVUX0JZVEVT', $writer] as $sensitive) {
            oauthCheck(!str_contains($logText, $sensitive), 'Upload diagnostic disclosed data outside its safe fields');
        }
        file_put_contents($log, str_repeat('x', 32000));
        $probe($diagnosticApp, $writer, $details);
        oauthCheck(filesize($log) === 32000, 'Upload diagnostic log is bounded');
        echo "PASS expiring OAuth upload diagnostics, exact rejection reasons, redaction and private log bounds\n";
    } else {
        echo "SKIP owner-only upload diagnostic log test on Windows\n";
    }

    $staticConfigure = $mcp($staticToken, 'tools/call', ['name' => 'configure_site', 'arguments' => ['articleDirectory' => '']]);
    $staticConfigureJson = json_decode((string) $staticConfigure->getBody(), true, flags: JSON_THROW_ON_ERROR);
    oauthCheck($staticConfigure->getStatusCode() === 200 && ($staticConfigureJson['error']['code'] ?? null) === -32602
        && str_contains($staticConfigureJson['error']['message'] ?? '', 'Tool not found') && !is_file("$tmp/site.json"),
        'Static bearer cannot invoke local-only configuration');
    $app->site->configureSite(articleDirectory: '');
    $fallbackDraft = $app->site->createPreview('oauth-owner-fallback.html', html: '<!doctype html><html><head><title>Fallback</title></head><body></body></html>');
    $fallbackRequest = $app->site->requestPublication($fallbackDraft['id'], $fallbackDraft['revision']);
    $fallbackReview = $app->handle(new ServerRequest('GET', $mounted->issuer . '/review/' . $fallbackRequest['requestId']));
    oauthCheck($fallbackReview->getStatusCode() === 200
        && str_contains((string) $fallbackReview->getBody(), 'Owner password')
        && !str_contains((string) $fallbackReview->getBody(), 'not configured'),
        'OAuth owner password hash is reused for independent publication approval');
    $fullGrant = $store->authorize($authorization);
    $fullTokens = $store->exchangeCode($fullGrant['code'], $mounted->clientId, $mounted->redirectUris[0], $mounted->resource, $verifier);
    $steppedUp = $mcp($fullTokens['access_token'], 'tools/call', ['name' => 'create_preview', 'arguments' => [
        'articlePath' => 'step-up.html', 'html' => '<!doctype html><html><head><title>Step up</title></head><body></body></html>',
    ]]);
    oauthCheck($steppedUp->getStatusCode() === 200
        && (json_decode((string) $steppedUp->getBody(), true)['result']['isError'] ?? true) === false,
        'New full-scope authorization completes step-up and invokes a write tool');
    echo "PASS MCP static bearer, OAuth bearer, tool scopes, and annotations\n";

    $cliConfig = "$tmp/config.json";
    file_put_contents($cliConfig, json_encode([
        'state_dir' => $tmp, 'service_url' => 'https://site.example.test', 'service_path_prefix' => '/_staticmate', 'oauth' => $settings['oauth'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $runCli = static function (array $arguments, string $config) {
        $process = proc_open(array_merge([PHP_BINARY, dirname(__DIR__) . '/bin/revoke-oauth.php'], $arguments),
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, ['STATICMATE_CONFIG' => $config]);
        oauthCheck(is_resource($process), 'OAuth revocation CLI starts');
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $stdout, $stderr];
    };
    [$listExit, $listOut] = $runCli(['--list'], $cliConfig);
    oauthCheck($listExit === 0, 'OAuth revocation CLI list succeeds');
    $listed = json_decode($listOut, true, flags: JSON_THROW_ON_ERROR);
    oauthCheck($listExit === 0 && count($listed) >= 1 && isset($listed[0]['id'], $listed[0]['client_id'], $listed[0]['scopes'])
        && !isset($listed[0]['token'], $listed[0]['token_hash']), 'CLI lists credential-free grant metadata');
    oauthCheck(!str_contains($listOut, $fullTokens['access_token']) && !str_contains($listOut, $fullTokens['refresh_token']), 'CLI never prints credentials');

    $cliGrant = $store->authorize($readOnly);
    $cliTokens = $store->exchangeCode($cliGrant['code'], $mounted->clientId, $mounted->redirectUris[0], $mounted->resource, $verifier);
    [$grantExit] = $runCli(['--grant', $cliGrant['grant_id']], $cliConfig);
    oauthCheck($grantExit === 0 && $store->validateAccessToken($cliTokens['access_token'], $mounted->clientId, $mounted->resource) === null, 'CLI revokes one grant');
    $allGrant = $store->authorize($readOnly);
    $allTokens = $store->exchangeCode($allGrant['code'], $mounted->clientId, $mounted->redirectUris[0], $mounted->resource, $verifier);
    [$allExit] = $runCli(['--all'], $cliConfig);
    oauthCheck($allExit === 0 && $store->validateAccessToken($allTokens['access_token'], $mounted->clientId, $mounted->resource) === null, 'CLI revokes all grants');
    [$invalidExit] = $runCli(['--unknown'], $cliConfig);
    oauthCheck($invalidExit === 2, 'CLI rejects invalid arguments');
    file_put_contents($cliConfig, json_encode(['state_dir' => $tmp, 'service_url' => 'https://site.example.test', 'service_path_prefix' => '/_staticmate', 'oauth' => null], JSON_THROW_ON_ERROR));
    [$disabledExit] = $runCli(['--list'], $cliConfig);
    oauthCheck($disabledExit === 1, 'CLI fails safely when OAuth is disabled');
    echo "PASS OAuth administrative grant revocation CLI\n";
} finally {
    if (is_dir($siteRoot)) {
        $siteItems = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($siteRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($siteItems as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($siteRoot);
    }
    if (is_dir($tmp)) {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($tmp);
    }
}
