<?php
declare(strict_types=1);

use StaticMate\OAuthStore;
use StaticMate\Problem;

require dirname(__DIR__) . '/vendor/autoload.php';

[$script, $stateDirectory, $refreshToken, $clientId, $resource, $output] = $argv;
try {
    $tokens = (new OAuthStore($stateDirectory))->refresh($refreshToken, $clientId, $resource);
    file_put_contents($output, json_encode(['ok' => true, 'access_token' => $tokens['access_token']], JSON_THROW_ON_ERROR));
} catch (Problem $problem) {
    file_put_contents($output, json_encode(['ok' => false, 'error' => $problem->getMessage()], JSON_THROW_ON_ERROR));
}
