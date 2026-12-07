<?php
declare(strict_types=1);

namespace StaticMate;

final class ApprovalStore
{
    private const SESSION_TTL = 900;
    private const LOGIN_LIMIT = 5;
    private const MAX_BROWSER_SESSIONS = 128;
    private const MAX_PEER_SESSIONS = 20;
    private readonly string $root;
    private readonly \Closure $clock;

    public function __construct(string $stateDir, ?callable $clock = null, private readonly int $ttl = 1800)
    {
        if ($ttl < 60 || $ttl > 86400) {
            throw new Problem('approval_request_ttl must be from 60 to 86400 seconds.');
        }
        $this->root = str_replace('\\', '/', $stateDir) . '/approvals';
        $this->clock = $clock === null ? static fn (): int => time() : $clock(...);
        if (!is_dir($this->root) && !@mkdir($this->root, 0700)) {
            throw new Problem('Cannot create the private approval state directory.');
        }
        if (!@chmod($this->root, 0700) && PHP_OS_FAMILY !== 'Windows') {
            throw new Problem('Cannot secure the private approval state directory.');
        }
    }

    public function createRequest(array $manifest, array $blobs): array
    {
        $this->prune();
        $id = bin2hex(random_bytes(16));
        $directory = "$this->root/$id";
        if (!@mkdir($directory, 0700) || (!@chmod($directory, 0700) && PHP_OS_FAMILY !== 'Windows')) {
            throw new Problem('Cannot create private approval request state.');
        }
        try {
            foreach ($blobs as $name => $content) {
                if (!preg_match('/^[a-f0-9]{32}$/D', (string) $name) || !is_string($content)) {
                    throw new Problem('Invalid private approval blob.');
                }
                $path = "$directory/$name.blob";
                if (@file_put_contents($path, $content, LOCK_EX) !== strlen($content)
                    || (!@chmod($path, 0600) && PHP_OS_FAMILY !== 'Windows')) {
                    throw new Problem('Could not store private approval bytes.');
                }
            }
            $now = ($this->clock)();
            $request = ['version' => 1, 'id' => $id, 'status' => 'pending', 'created_at' => $now,
                'expires_at' => $now + $this->ttl, 'manifest' => $manifest];
            $this->write($request);
            return $request;
        } catch (\Throwable $error) {
            $this->removeDirectory($directory);
            throw $error;
        }
    }

    public function request(string $id): array
    {
        $this->requireId($id);
        $path = "$this->root/$id/request.json";
        $json = is_file($path) ? @file_get_contents($path) : false;
        if ($json === false) {
            throw new Problem('Publication request not found.');
        }
        try {
            $request = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new Problem('Private approval request state is invalid.', previous: $error);
        }
        if (!is_array($request) || ($request['version'] ?? null) !== 1 || ($request['id'] ?? null) !== $id
            || !is_array($request['manifest'] ?? null) || !is_string($request['status'] ?? null)) {
            throw new Problem('Private approval request state is invalid.');
        }
        if ($request['status'] === 'pending' && ($request['expires_at'] ?? 0) < ($this->clock)()) {
            $request['status'] = 'stale';
            $request['finished_at'] = ($this->clock)();
            $request['error'] = 'Publication request expired.';
            $this->write($request);
        }
        return $request;
    }

    public function transition(string $id, string $expected, string $next, array $fields = []): array
    {
        $request = $this->request($id);
        if ($request['status'] !== $expected) {
            throw new Problem('Publication request is no longer pending.');
        }
        $allowed = ['pending' => ['executing', 'stale'], 'executing' => ['published', 'failed', 'stale']];
        if (!in_array($next, $allowed[$expected] ?? [], true)) {
            throw new Problem('Invalid publication request transition.');
        }
        $request['status'] = $next;
        foreach ($fields as $key => $value) {
            $request[$key] = $value;
        }
        if (in_array($next, ['published', 'failed', 'stale'], true)) {
            $request['finished_at'] = ($this->clock)();
        }
        $this->write($request);
        return $request;
    }

    public function blob(string $requestId, string $name): string
    {
        $this->requireId($requestId);
        if (!preg_match('/^[a-f0-9]{32}$/D', $name)) {
            throw new Problem('Invalid private approval blob.');
        }
        $content = @file_get_contents("$this->root/$requestId/$name.blob");
        if ($content === false) {
            throw new Problem('Private approval bytes are unavailable.');
        }
        return $content;
    }

    public function prune(): void
    {
        $cutoff = ($this->clock)() - 604800;
        foreach (glob($this->root . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
            $id = basename($directory);
            if (!preg_match('/^[a-f0-9]{32}$/D', $id)) {
                continue;
            }
            try {
                $request = $this->request($id);
                if (in_array($request['status'], ['published', 'failed', 'stale'], true)
                    && ($request['finished_at'] ?? PHP_INT_MAX) < $cutoff) {
                    $this->removeDirectory($directory);
                }
            } catch (Problem) {
                continue;
            }
        }
    }

    public function createSession(string $requestId, string $peer): ?array
    {
        $this->requireId($requestId);
        return $this->locked(function () use ($requestId, $peer): ?array {
            $now = ($this->clock)();
            $peerHash = hash('sha256', 'peer:' . $peer);
            $sessionPaths = glob($this->root . '/session-*.json');
            $ratePaths = glob($this->root . '/rate-*.json');
            if ($sessionPaths === false || $ratePaths === false) {
                throw new Problem('Cannot inspect private approval browser state.');
            }
            $live = 0;
            $peerLive = 0;
            foreach ($sessionPaths as $path) {
                $name = basename($path, '.json');
                $session = $this->readNamed($name);
                if ($session === null || ($session['expires_at'] ?? 0) < $now) {
                    $this->removeNamed($name);
                    continue;
                }
                ++$live;
                if (($session['peer_hash'] ?? null) === $peerHash) {
                    ++$peerLive;
                }
            }
            foreach ($ratePaths as $path) {
                $name = basename($path, '.json');
                $rate = $this->readNamed($name);
                if ($rate === null || ($rate['started_at'] ?? 0) + self::SESSION_TTL < $now) {
                    $this->removeNamed($name);
                }
            }
            if ($live >= self::MAX_BROWSER_SESSIONS || $peerLive >= self::MAX_PEER_SESSIONS) {
                return null;
            }
            $handle = bin2hex(random_bytes(32));
            $csrf = bin2hex(random_bytes(32));
            $session = ['request_id' => $requestId, 'csrf_hash' => hash('sha256', $csrf),
                'peer_hash' => $peerHash, 'failures' => 0,
                'created_at' => $now, 'expires_at' => $now + self::SESSION_TTL];
            $this->writeNamed('session-' . hash('sha256', $handle), $session);
            return ['handle' => $handle, 'csrf' => $csrf];
        });
    }

    public function session(string $handle): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $handle)) {
            return null;
        }
        $name = 'session-' . hash('sha256', $handle);
        $session = $this->readNamed($name);
        if ($session === null || !is_string($session['request_id'] ?? null)
            || !is_string($session['csrf_hash'] ?? null) || ($session['expires_at'] ?? 0) < ($this->clock)()) {
            $this->removeNamed($name);
            return null;
        }
        return $session;
    }

    public function verifyCsrf(string $handle, string $csrf): bool
    {
        $session = $this->session($handle);
        return $session !== null && preg_match('/^[a-f0-9]{64}$/D', $csrf) === 1
            && hash_equals($session['csrf_hash'], hash('sha256', $csrf));
    }

    public function consumeSession(string $handle, string $csrf): ?array
    {
        return $this->locked(function () use ($handle, $csrf): ?array {
            if (!$this->verifyCsrf($handle, $csrf)) {
                return null;
            }
            $session = $this->session($handle);
            $this->removeNamed('session-' . hash('sha256', $handle));
            return $session;
        });
    }

    public function recordLoginFailure(string $handle, string $peer): void
    {
        $this->locked(fn () => $this->incrementFailure($handle, $peer));
    }

    public function loginRetryAfter(string $handle, string $peer): int
    {
        return $this->locked(fn (): int => $this->retryAfter($handle, $peer));
    }

    public function reserveLoginAttempt(string $handle, string $peer): int
    {
        return $this->locked(function () use ($handle, $peer): int {
            $retry = $this->retryAfter($handle, $peer);
            if ($retry > 0) {
                return $retry;
            }
            $this->incrementFailure($handle, $peer);
            return 0;
        });
    }

    public function releaseSuccessfulLogin(string $handle, string $peer): void
    {
        $this->locked(function () use ($handle, $peer): void {
            $session = $this->session($handle);
            if ($session !== null && ($session['failures'] ?? 0) > 0) {
                --$session['failures'];
                $this->writeNamed('session-' . hash('sha256', $handle), $session);
            }
            $name = 'rate-' . hash('sha256', 'peer:' . $peer);
            $rate = $this->readNamed($name);
            if ($rate !== null && ($rate['failures'] ?? 0) > 0) {
                --$rate['failures'];
                $this->writeNamed($name, $rate);
            }
        });
    }

    private function incrementFailure(string $handle, string $peer): void
    {
        $session = $this->session($handle);
        if ($session !== null) {
            ++$session['failures'];
            $this->writeNamed('session-' . hash('sha256', $handle), $session);
        }
        $name = 'rate-' . hash('sha256', 'peer:' . $peer);
        $rate = $this->readNamed($name);
        $now = ($this->clock)();
        if ($rate === null || ($rate['started_at'] ?? 0) + self::SESSION_TTL < $now) {
            $rate = ['started_at' => $now, 'failures' => 0];
        }
        ++$rate['failures'];
        $this->writeNamed($name, $rate);
    }

    private function retryAfter(string $handle, string $peer): int
    {
        $now = ($this->clock)();
        $session = $this->session($handle);
        $rate = $this->readNamed('rate-' . hash('sha256', 'peer:' . $peer));
        $sessionBlocked = ($session['failures'] ?? 0) >= self::LOGIN_LIMIT;
        $peerBlocked = ($rate['failures'] ?? 0) >= self::LOGIN_LIMIT
            && ($rate['started_at'] ?? 0) + self::SESSION_TTL >= $now;
        if (!$sessionBlocked && !$peerBlocked) {
            return 0;
        }
        $until = $sessionBlocked ? ($session['expires_at'] ?? $now) : (($rate['started_at'] ?? $now) + self::SESSION_TTL);
        return max(1, $until - $now);
    }

    private function locked(callable $action): mixed
    {
        $lock = @fopen($this->root . '/browser.lock', 'c');
        if ($lock === false) {
            throw new Problem('Cannot open private approval browser lock.');
        }
        try {
            if (!@chmod($this->root . '/browser.lock', 0600) && PHP_OS_FAMILY !== 'Windows') {
                throw new Problem('Cannot secure private approval browser lock.');
            }
            if (!flock($lock, LOCK_EX)) {
                throw new Problem('Could not lock private approval browser state.');
            }
            return $action();
        } finally {
            fclose($lock);
        }
    }

    private function write(array $request): void
    {
        $directory = "$this->root/{$request['id']}";
        $temporary = "$directory/request-" . bin2hex(random_bytes(8)) . '.tmp';
        $json = json_encode($request, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (@file_put_contents($temporary, $json, LOCK_EX) !== strlen($json)
            || (!@chmod($temporary, 0600) && PHP_OS_FAMILY !== 'Windows')
            || !@rename($temporary, "$directory/request.json")) {
            @unlink($temporary);
            throw new Problem('Could not persist private approval request state.');
        }
    }

    private function readNamed(string $name): ?array
    {
        $path = "$this->root/$name.json";
        $json = is_file($path) ? @file_get_contents($path) : false;
        if ($json === false) {
            return null;
        }
        try {
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        return is_array($data) ? $data : null;
    }

    private function writeNamed(string $name, array $data): void
    {
        $temporary = "$this->root/$name-" . bin2hex(random_bytes(8)) . '.tmp';
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (@file_put_contents($temporary, $json, LOCK_EX) !== strlen($json)
            || (!@chmod($temporary, 0600) && PHP_OS_FAMILY !== 'Windows')
            || !@rename($temporary, "$this->root/$name.json")) {
            @unlink($temporary);
            throw new Problem('Could not persist private approval browser state.');
        }
    }

    private function removeNamed(string $name): void
    {
        $path = "$this->root/$name.json";
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function requireId(string $id): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) {
            throw new Problem('Invalid publication request ID.');
        }
    }

    private function removeDirectory(string $directory): void
    {
        foreach (glob($directory . '/*') ?: [] as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        @rmdir($directory);
    }
}
