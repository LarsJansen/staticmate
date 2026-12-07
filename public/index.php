<?php
declare(strict_types=1);

use Http\Discovery\Psr17Factory;
use Laminas\HttpHandlerRunner\Emitter\SapiEmitter;
use StaticMate\App;

ini_set('display_errors', '0');
umask(0077);

try {
    require dirname(__DIR__) . '/vendor/autoload.php';
    $file = getenv('STATICMATE_CONFIG') ?: dirname(__DIR__) . '/config.json';
    $json = @file_get_contents($file);
    if ($json === false) {
        throw new RuntimeException('Missing private StaticMate configuration.');
    }
    $settings = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    $request = (new Psr17Factory())->createServerRequestFromGlobals();
    (new SapiEmitter())->emit((new App($settings))->handle($request));
} catch (Throwable $error) {
    error_log('StaticMate request failed (' . get_class($error) . '). Check installation and configuration.');
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo "StaticMate could not complete the request. Check the server configuration and logs.\n";
    }
}
