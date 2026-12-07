<?php
declare(strict_types=1);

namespace StaticMate;

final class OAuthStore
{
    private const SESSION_TTL = 900;
    private const CODE_TTL = 300;
    private const ACCESS_TTL = 3600;
    private const REFRESH_TTL = 7776000;
    private const LOGIN_WINDOW = 900;
    private const LOGIN_LIMIT = 5;
    private const AUTHORIZATION_WINDOW = 900;
    private const AUTHORIZATION_LIMIT = 20;
    private const MAX_SESSIONS = 128;
    private const PRUNE_GRACE = 3600;

    private readonly string $directory;
    private readonly string $statePath;
    private readonly string $lockPath;
    private readonly \Closure $clock;

    public function __construct(string $stateDirectory, ?callable $clock = null)
    {
        $this->directory = rtrim(str_replace('\\', '/', $stateDirectory), '/') . '/oauth';
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700)) {
            throw new Problem('Cannot create the private OAuth state directory.');
        }
        if (!@chmod($this->directory, 0700) && PHP_OS_FAMILY !== 'Windows') {
            throw new Problem('Cannot secure the private OAuth state directory.');
        }
        $this->statePath = $this->directory . '/state.json';
        $this->lockPath = $this->directory . '/state.lock';
        $this->clock = $clock === null ? static fn (): int => time() : \Closure::fromCallable($clock);
    }

    /** @return array{handle:string,csrf:string}|null */
    public function createSession(array $authorization, string $peer): ?array
    {
        return $this->mutate(function (array &$state) use ($authorization, $peer): ?array {
            if (count($state['sessions']) >= self::MAX_SESSIONS) {
                return null;
            }
            $peerKey = self::digest('authorize:' . $peer);
            $limit = $state['authorization_limits'][$peerKey] ?? ['started_at' => $this->now(), 'created' => 0];
            if (($limit['started_at'] ?? 0) + self::AUTHORIZATION_WINDOW <= $this->now()) {
                $limit = ['started_at' => $this->now(), 'created' => 0];
            }
            if (($limit['created'] ?? 0) >= self::AUTHORIZATION_LIMIT) {
                return null;
            }
            ++$limit['created'];
            $state['authorization_limits'][$peerKey] = $limit;
            $handle = self::opaque();
            $csrf = self::opaque();
            $state['sessions'][self::digest($handle)] = [
                'csrf_hash' => self::digest($csrf),
                'authorization' => $authorization,
                'authenticated' => false,
                'created_at' => $this->now(),
                'expires_at' => $this->now() + self::SESSION_TTL,
                'failures' => 0,
            ];
            return compact('handle', 'csrf');
        });
    }

    public function session(string $handle): ?array
    {
        return $this->read(function (array $state) use ($handle): ?array {
            $session = $state['sessions'][self::digest($handle)] ?? null;
            return is_array($session) && ($session['expires_at'] ?? 0) > $this->now() ? $session : null;
        });
    }

    public function verifyCsrf(string $handle, string $csrf): bool
    {
        $session = $this->session($handle);
        return $session !== null && hash_equals($session['csrf_hash'], self::digest($csrf));
    }

    /** @return array{handle:string,csrf:string} */
    public function authenticateSession(string $handle): array
    {
        return $this->mutate(function (array &$state) use ($handle): array {
            $key = self::digest($handle);
            $session = $state['sessions'][$key] ?? null;
            if (!is_array($session) || ($session['expires_at'] ?? 0) <= $this->now()) {
                throw new Problem('OAuth owner session expired.');
            }
            unset($state['sessions'][$key]);
            $newHandle = self::opaque();
            $csrf = self::opaque();
            $session['csrf_hash'] = self::digest($csrf);
            $session['authenticated'] = true;
            $session['failures'] = 0;
            $session['expires_at'] = $this->now() + self::SESSION_TTL;
            $state['sessions'][self::digest($newHandle)] = $session;
            return ['handle' => $newHandle, 'csrf' => $csrf];
        });
    }

    public function consumeSession(string $handle, string $csrf): ?array
    {
        return $this->mutate(function (array &$state) use ($handle, $csrf): ?array {
            $key = self::digest($handle);
            $session = $state['sessions'][$key] ?? null;
            if (!is_array($session) || ($session['expires_at'] ?? 0) <= $this->now() || !($session['authenticated'] ?? false)
                || !hash_equals($session['csrf_hash'], self::digest($csrf))) {
                return null;
            }
            unset($state['sessions'][$key]);
            return $session['authorization'];
        });
    }

    public function recordLoginFailure(string $handle, string $peer): void
    {
        $this->mutate(function (array &$state) use ($handle, $peer): null {
            $this->incrementLoginAttempts($state, $handle, $peer);
            return null;
        });
    }

    // Count all password attempts, including successful ones, before doing the
    // expensive password check. Parallel requests share the same locked budget.
    public function reserveLoginAttempt(string $handle, string $peer): int
    {
        return $this->mutate(function (array &$state) use ($handle, $peer): int {
            $retry = $this->retryAfter($state, $handle, $peer);
            if ($retry > 0) {
                return $retry;
            }
            $this->incrementLoginAttempts($state, $handle, $peer);
            return 0;
        });
    }

    public function loginRetryAfter(string $handle, string $peer): int
    {
        return $this->read(fn (array $state): int => $this->retryAfter($state, $handle, $peer));
    }

    private function incrementLoginAttempts(array &$state, string $handle, string $peer): void
    {
        $sessionKey = self::digest($handle);
        if (isset($state['sessions'][$sessionKey])) {
            ++$state['sessions'][$sessionKey]['failures'];
        }
        $peerKey = self::digest('peer:' . $peer);
        $now = $this->now();
        $limit = $state['rate_limits'][$peerKey] ?? ['started_at' => $now, 'failures' => 0];
        if (($limit['started_at'] ?? 0) + self::LOGIN_WINDOW <= $now) {
            $limit = ['started_at' => $now, 'failures' => 0];
        }
        ++$limit['failures'];
        $state['rate_limits'][$peerKey] = $limit;
    }

    private function retryAfter(array $state, string $handle, string $peer): int
    {
        $now = $this->now();
        $session = $state['sessions'][self::digest($handle)] ?? [];
        $limit = $state['rate_limits'][self::digest('peer:' . $peer)] ?? [];
        $sessionUntil = ($session['failures'] ?? 0) >= self::LOGIN_LIMIT
            ? (int) ($session['expires_at'] ?? 0) : 0;
        $peerUntil = ($limit['failures'] ?? 0) >= self::LOGIN_LIMIT
            ? (int) ($limit['started_at'] ?? 0) + self::LOGIN_WINDOW : 0;
        return max(0, max($sessionUntil, $peerUntil) - $now);
    }

    /** @return array{code:string,grant_id:string} */
    public function authorize(array $authorization): array
    {
        return $this->mutate(function (array &$state) use ($authorization): array {
            $grantId = bin2hex(random_bytes(16));
            $code = self::opaque();
            $state['grants'][$grantId] = [
                'client_id' => $authorization['client_id'],
                'resource' => $authorization['resource'],
                'scopes' => array_values($authorization['scopes']),
                'created_at' => $this->now(),
                'revoked_at' => null,
            ];
            $state['codes'][self::digest($code)] = [
                'grant_id' => $grantId,
                'client_id' => $authorization['client_id'],
                'redirect_uri' => $authorization['redirect_uri'],
                'resource' => $authorization['resource'],
                'scopes' => array_values($authorization['scopes']),
                'code_challenge' => $authorization['code_challenge'],
                'expires_at' => $this->now() + self::CODE_TTL,
                'used_at' => null,
            ];
            return ['code' => $code, 'grant_id' => $grantId];
        });
    }

    public function exchangeCode(string $code, string $clientId, string $redirectUri, string $resource, string $verifier): array
    {
        return $this->mutate(function (array &$state) use ($code, $clientId, $redirectUri, $resource, $verifier): array {
            $key = self::digest($code);
            $record = $state['codes'][$key] ?? null;
            if (!is_array($record)) {
                throw new Problem('Invalid authorization code.');
            }
            if ($record['used_at'] !== null) {
                throw new Problem('Authorization code was already used.');
            }
            if ($record['expires_at'] <= $this->now()) {
                throw new Problem('Authorization code expired.');
            }
            $grant = $state['grants'][$record['grant_id']] ?? null;
            if (!is_array($grant) || $grant['revoked_at'] !== null
                || !hash_equals($grant['client_id'], $record['client_id'])
                || !hash_equals($grant['resource'], $record['resource'])
                || $grant['scopes'] !== $record['scopes']) {
                throw new Problem('Authorization grant was revoked or is invalid.');
            }
            if (!hash_equals($record['client_id'], $clientId) || !hash_equals($record['redirect_uri'], $redirectUri)
                || !hash_equals($record['resource'], $resource)) {
                throw new Problem('Authorization code binding mismatch.');
            }
            if (!self::validVerifier($verifier) || !hash_equals($record['code_challenge'], self::challenge($verifier))) {
                throw new Problem('Authorization code PKCE verification failed.');
            }
            $state['codes'][$key]['used_at'] = $this->now();
            return $this->issueTokens($state, $record['grant_id'], $record['scopes']);
        });
    }

    public function refresh(string $refreshToken, string $clientId, string $resource, ?array $scopes = null): array
    {
        $result = $this->mutate(function (array &$state) use ($refreshToken, $clientId, $resource, $scopes): array {
            $key = self::digest($refreshToken);
            $record = $state['refresh_tokens'][$key] ?? null;
            if (!is_array($record)) {
                return ['error' => 'Invalid refresh token.'];
            }
            if (($record['status'] ?? null) === 'rotated') {
                $this->revokeGrantState($state, $record['grant_id']);
                return ['error' => 'Refresh token replay detected.'];
            }
            if (($record['status'] ?? null) !== 'active' || $record['expires_at'] <= $this->now()) {
                return ['error' => 'Invalid or expired refresh token.'];
            }
            $grant = $state['grants'][$record['grant_id']] ?? null;
            if (!is_array($grant) || $grant['revoked_at'] !== null || !hash_equals($grant['client_id'], $clientId)
                || !hash_equals($grant['resource'], $resource)) {
                return ['error' => 'Refresh token binding mismatch.'];
            }
            $nextScopes = $scopes ?? $record['scopes'];
            if ($nextScopes === [] || array_diff($nextScopes, $record['scopes']) !== []) {
                return ['error' => 'Refresh scope escalation is forbidden.'];
            }
            $state['refresh_tokens'][$key]['status'] = 'rotated';
            $state['refresh_tokens'][$key]['rotated_at'] = $this->now();
            return $this->issueTokens($state, $record['grant_id'], array_values($nextScopes));
        });
        if (isset($result['error'])) {
            throw new Problem($result['error']);
        }
        return $result;
    }

    public function validateAccessToken(string $token, string $clientId, string $resource): ?array
    {
        return $this->read(function (array $state) use ($token, $clientId, $resource): ?array {
            $record = $state['access_tokens'][self::digest($token)] ?? null;
            if (!is_array($record) || $record['revoked_at'] !== null || $record['expires_at'] <= $this->now()) {
                return null;
            }
            $grant = $state['grants'][$record['grant_id']] ?? null;
            if (!is_array($grant) || $grant['revoked_at'] !== null || !hash_equals($grant['client_id'], $clientId)
                || !hash_equals($grant['resource'], $resource)) {
                return null;
            }
            return ['grant_id' => $record['grant_id'], 'client_id' => $clientId, 'resource' => $resource, 'scopes' => $record['scopes']];
        });
    }

    public function revokeToken(string $token): void
    {
        $this->mutate(function (array &$state) use ($token): null {
            $key = self::digest($token);
            if (isset($state['access_tokens'][$key])) {
                $state['access_tokens'][$key]['revoked_at'] = $this->now();
            } elseif (isset($state['refresh_tokens'][$key])) {
                $this->revokeGrantState($state, $state['refresh_tokens'][$key]['grant_id']);
            }
            return null;
        });
    }

    public function revokeGrant(string $grantId): bool
    {
        return $this->mutate(function (array &$state) use ($grantId): bool {
            if (!isset($state['grants'][$grantId])) {
                return false;
            }
            $this->revokeGrantState($state, $grantId);
            return true;
        });
    }

    public function revokeAllGrants(): int
    {
        return $this->mutate(function (array &$state): int {
            $count = 0;
            foreach (array_keys($state['grants']) as $grantId) {
                if ($state['grants'][$grantId]['revoked_at'] === null) {
                    $this->revokeGrantState($state, $grantId);
                    ++$count;
                }
            }
            return $count;
        });
    }

    public function listGrants(): array
    {
        return $this->read(function (array $state): array {
            $grants = [];
            foreach ($state['grants'] as $id => $grant) {
                $grants[] = ['id' => $id] + $grant;
            }
            usort($grants, static fn (array $a, array $b): int => $a['created_at'] <=> $b['created_at'] ?: strcmp($a['id'], $b['id']));
            return $grants;
        });
    }

    private function issueTokens(array &$state, string $grantId, array $scopes): array
    {
        $access = self::opaque();
        $refresh = self::opaque();
        $state['access_tokens'][self::digest($access)] = [
            'grant_id' => $grantId, 'scopes' => $scopes, 'expires_at' => $this->now() + self::ACCESS_TTL, 'revoked_at' => null,
        ];
        $state['refresh_tokens'][self::digest($refresh)] = [
            'grant_id' => $grantId, 'scopes' => $scopes, 'expires_at' => $this->now() + self::REFRESH_TTL,
            'status' => 'active', 'created_at' => $this->now(), 'rotated_at' => null,
        ];
        return [
            'token_type' => 'Bearer', 'access_token' => $access, 'expires_in' => self::ACCESS_TTL,
            'refresh_token' => $refresh, 'scope' => implode(' ', $scopes),
        ];
    }

    private function revokeGrantState(array &$state, string $grantId): void
    {
        if (!isset($state['grants'][$grantId])) {
            return;
        }
        $state['grants'][$grantId]['revoked_at'] ??= $this->now();
        foreach ($state['access_tokens'] as &$token) {
            if ($token['grant_id'] === $grantId) {
                $token['revoked_at'] ??= $this->now();
            }
        }
        unset($token);
        foreach ($state['refresh_tokens'] as &$token) {
            if ($token['grant_id'] === $grantId && $token['status'] === 'active') {
                $token['status'] = 'revoked';
            }
        }
        unset($token);
    }

    private function mutate(callable $action): mixed
    {
        $lock = $this->openLock();
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new Problem('Could not acquire the OAuth state lock.');
            }
            $state = $this->loadState();
            $this->prune($state);
            $result = $action($state);
            $this->saveState($state);
            return $result;
        } finally {
            fclose($lock);
        }
    }

    private function read(callable $action): mixed
    {
        $lock = $this->openLock();
        try {
            if (!flock($lock, LOCK_SH)) {
                throw new Problem('Could not acquire the OAuth state lock.');
            }
            return $action($this->loadState());
        } finally {
            fclose($lock);
        }
    }

    /** @return resource */
    private function openLock()
    {
        $lock = @fopen($this->lockPath, 'c');
        if ($lock === false) {
            throw new Problem('Cannot open the private OAuth state lock.');
        }
        @chmod($this->lockPath, 0600);
        return $lock;
    }

    private function loadState(): array
    {
        if (!is_file($this->statePath)) {
            return $this->emptyState();
        }
        $json = @file_get_contents($this->statePath);
        if ($json === false) {
            throw new Problem('Could not read private OAuth state.');
        }
        try {
            $state = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new Problem('Private OAuth state is invalid.', previous: $error);
        }
        if (!is_array($state) || ($state['version'] ?? null) !== 1) {
            throw new Problem('Private OAuth state has an unsupported format.');
        }
        foreach ($this->emptyState() as $key => $default) {
            if (!array_key_exists($key, $state)) {
                $state[$key] = $default;
            } elseif ($key !== 'version' && !is_array($state[$key])) {
                throw new Problem('Private OAuth state is invalid.');
            }
        }
        return $state;
    }

    private function emptyState(): array
    {
        return ['version' => 1, 'sessions' => [], 'authorization_limits' => [], 'rate_limits' => [],
            'grants' => [], 'codes' => [], 'access_tokens' => [], 'refresh_tokens' => []];
    }

    private function saveState(array $state): void
    {
        $temporary = $this->directory . '/state-' . bin2hex(random_bytes(16)) . '.tmp';
        $file = @fopen($temporary, 'xb');
        if ($file === false) {
            throw new Problem('Cannot create a private OAuth state file.');
        }
        try {
            $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $offset = 0;
            while ($offset < strlen($json)) {
                $written = fwrite($file, substr($json, $offset));
                if ($written === false || $written === 0) {
                    throw new Problem('Could not write private OAuth state.');
                }
                $offset += $written;
            }
            if (!@chmod($temporary, 0600) || !fflush($file) || (function_exists('fsync') && !fsync($file))) {
                throw new Problem('Could not flush private OAuth state.');
            }
        } finally {
            fclose($file);
        }
        try {
            if (PHP_OS_FAMILY !== 'Windows') {
                if (!@\rename($temporary, $this->statePath)) {
                    throw new Problem('Could not atomically replace private OAuth state.');
                }
                return;
            }
            $backup = $this->directory . '/state.backup';
            if (is_file($this->statePath) && !@\rename($this->statePath, $backup)) {
                throw new Problem('Could not prepare private OAuth state replacement.');
            }
            if (!@\rename($temporary, $this->statePath)) {
                if (is_file($backup)) {
                    @\rename($backup, $this->statePath);
                }
                throw new Problem('Could not replace private OAuth state.');
            }
            if (is_file($backup)) {
                @\unlink($backup);
            }
        } finally {
            if (is_file($temporary)) {
                @\unlink($temporary);
            }
        }
    }

    private function prune(array &$state): void
    {
        foreach ($state['sessions'] as $key => $session) {
            if (($session['expires_at'] ?? 0) <= $this->now()) {
                unset($state['sessions'][$key]);
            }
        }
        foreach ($state['rate_limits'] as $key => $limit) {
            if (($limit['started_at'] ?? 0) + self::LOGIN_WINDOW <= $this->now()) {
                unset($state['rate_limits'][$key]);
            }
        }
        foreach ($state['authorization_limits'] as $key => $limit) {
            if (($limit['started_at'] ?? 0) + self::AUTHORIZATION_WINDOW <= $this->now()) {
                unset($state['authorization_limits'][$key]);
            }
        }
        foreach ($state['codes'] as $key => $code) {
            if (($code['expires_at'] ?? 0) + self::PRUNE_GRACE <= $this->now()) {
                unset($state['codes'][$key]);
            }
        }
        foreach ($state['access_tokens'] as $key => $token) {
            if (($token['expires_at'] ?? 0) <= $this->now() || ($token['revoked_at'] ?? null) !== null) {
                unset($state['access_tokens'][$key]);
            }
        }
        foreach ($state['refresh_tokens'] as $key => $token) {
            $grant = $state['grants'][$token['grant_id'] ?? ''] ?? null;
            if (($token['expires_at'] ?? 0) + self::PRUNE_GRACE <= $this->now()
                || !is_array($grant) || ($grant['revoked_at'] ?? null) !== null) {
                unset($state['refresh_tokens'][$key]);
            }
        }
    }

    private function now(): int
    {
        return ($this->clock)();
    }

    private static function opaque(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private static function digest(string $value): string
    {
        return hash('sha256', $value);
    }

    private static function validVerifier(string $verifier): bool
    {
        return preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $verifier) === 1;
    }

    private static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }
}
