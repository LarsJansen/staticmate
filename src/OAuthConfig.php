<?php
declare(strict_types=1);

namespace StaticMate;

final class OAuthConfig
{
    /** @param list<string> $redirectUris */
    private function __construct(
        public readonly string $clientId,
        public readonly array $redirectUris,
        public readonly string $ownerPasswordHash,
        public readonly string $readScope,
        public readonly string $writeScope,
        public readonly string $issuer,
        public readonly string $resource,
        public readonly string $protectedResourceMetadataPath,
        public readonly string $protectedResourceMetadataUrl,
        public readonly string $authorizationServerMetadataPath,
        public readonly string $authorizationEndpoint,
        public readonly string $tokenEndpoint,
        public readonly string $revocationEndpoint,
    ) {
    }

    public static function fromSettings(array $settings, string $serviceUrl, string $prefix): ?self
    {
        if (!array_key_exists('oauth', $settings) || $settings['oauth'] === null) {
            return null;
        }
        if (!is_array($settings['oauth'])) {
            throw new Problem('Configure oauth as an object or null.');
        }
        $oauth = $settings['oauth'];
        foreach (['client_id', 'redirect_uris', 'owner_password_hash', 'read_scope', 'write_scope'] as $key) {
            if (!array_key_exists($key, $oauth)) {
                throw new Problem("Configure oauth.$key.");
            }
        }
        $clientId = $oauth['client_id'];
        if (!is_string($clientId) || preg_match('/^[A-Za-z0-9._~-]{1,128}$/D', $clientId) !== 1) {
            throw new Problem('Configure oauth.client_id as a stable public identifier.');
        }
        if (!is_array($oauth['redirect_uris']) || $oauth['redirect_uris'] === [] || !array_is_list($oauth['redirect_uris'])) {
            throw new Problem('Configure at least one exact oauth redirect URI.');
        }
        $redirectUris = [];
        foreach ($oauth['redirect_uris'] as $redirect) {
            if (!self::validRedirect($redirect)) {
                throw new Problem('Configure each oauth redirect URI as an exact HTTPS URL without credentials or a fragment.');
            }
            $redirectUris[] = $redirect;
        }
        if (count(array_unique($redirectUris)) !== count($redirectUris)) {
            throw new Problem('Configure unique oauth redirect URIs.');
        }
        $passwordHash = $oauth['owner_password_hash'];
        if (!is_string($passwordHash) || (password_get_info($passwordHash)['algoName'] ?? 'unknown') === 'unknown') {
            throw new Problem('Configure oauth.owner_password_hash using password_hash().');
        }
        $readScope = self::scope($oauth['read_scope'], 'read_scope');
        $writeScope = self::scope($oauth['write_scope'], 'write_scope');
        if (hash_equals($readScope, $writeScope)) {
            throw new Problem('Configure distinct OAuth read and write scopes.');
        }

        $issuer = $serviceUrl . $prefix;
        $resource = $issuer . '/mcp';
        $protectedPath = '/.well-known/oauth-protected-resource' . $prefix . '/mcp';
        $authorizationMetadataPath = '/.well-known/oauth-authorization-server' . $prefix;

        return new self(
            $clientId,
            $redirectUris,
            $passwordHash,
            $readScope,
            $writeScope,
            $issuer,
            $resource,
            $protectedPath,
            $serviceUrl . $protectedPath,
            $authorizationMetadataPath,
            $issuer . '/oauth/authorize',
            $issuer . '/oauth/token',
            $issuer . '/oauth/revoke',
        );
    }

    public function allowsRedirect(string $redirectUri): bool
    {
        foreach ($this->redirectUris as $registered) {
            if (hash_equals($registered, $redirectUri)) {
                return true;
            }
        }
        return false;
    }

    private static function validRedirect(mixed $redirect): bool
    {
        if (!is_string($redirect) || $redirect === '' || preg_match('/[\x00-\x20\x7F]/', $redirect) === 1
            || filter_var($redirect, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($redirect);
        return is_array($parts) && ($parts['scheme'] ?? null) === 'https' && isset($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment']);
    }

    private static function scope(mixed $scope, string $name): string
    {
        if (!is_string($scope) || preg_match('/^[\x21\x23-\x5B\x5D-\x7E]{1,128}$/D', $scope) !== 1) {
            throw new Problem("Configure oauth.$name as one valid OAuth scope token.");
        }
        return $scope;
    }
}
