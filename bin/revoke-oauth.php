<?php
declare(strict_types=1);

use StaticMate\OAuthConfig;
use StaticMate\OAuthStore;
use StaticMate\Problem;

require dirname(__DIR__) . '/vendor/autoload.php';

function usage(): never
{
    fwrite(STDERR, "Usage: php bin/revoke-oauth.php --list | --grant <id> | --all\n");
    exit(2);
}

try {
    $file = getenv('STATICMATE_CONFIG') ?: dirname(__DIR__) . '/config.json';
    $json = is_file($file) ? file_get_contents($file) : false;
    if ($json === false) {
        throw new Problem('Missing private StaticMate configuration.');
    }
    $settings = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($settings) || !is_string($settings['state_dir'] ?? null)
        || !is_string($settings['service_url'] ?? null) || !is_string($settings['service_path_prefix'] ?? null)) {
        throw new Problem('Invalid StaticMate configuration.');
    }
    $config = OAuthConfig::fromSettings($settings, rtrim(strtolower($settings['service_url']), '/'), $settings['service_path_prefix']);
    if ($config === null) {
        throw new Problem('OAuth is not configured.');
    }
    $store = new OAuthStore($settings['state_dir']);
    $arguments = array_slice($argv, 1);
    if ($arguments === ['--list']) {
        $safe = array_map(static fn (array $grant): array => [
            'id' => $grant['id'], 'client_id' => $grant['client_id'], 'resource' => $grant['resource'],
            'scopes' => $grant['scopes'], 'created_at' => $grant['created_at'], 'revoked_at' => $grant['revoked_at'],
        ], $store->listGrants());
        fwrite(STDOUT, json_encode($safe, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL);
        exit(0);
    }
    if (count($arguments) === 2 && $arguments[0] === '--grant' && preg_match('/^[a-f0-9]{32}$/D', $arguments[1]) === 1) {
        if (!$store->revokeGrant($arguments[1])) {
            fwrite(STDERR, "OAuth grant not found.\n");
            exit(1);
        }
        fwrite(STDOUT, "Revoked OAuth grant {$arguments[1]}.\n");
        exit(0);
    }
    if ($arguments === ['--all']) {
        $count = $store->revokeAllGrants();
        fwrite(STDOUT, "Revoked $count active OAuth grant(s).\n");
        exit(0);
    }
    usage();
} catch (JsonException|Problem $error) {
    fwrite(STDERR, 'StaticMate OAuth revocation failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
