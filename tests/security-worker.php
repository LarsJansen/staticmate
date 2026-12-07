<?php
declare(strict_types=1);

use Nyholm\Psr7\ServerRequest;
use StaticMate\App;
use StaticMate\ApprovalStore;
use StaticMate\OAuthStore;

/** Start separate PHP processes and release them together after they are ready. */
function runSecurityWorkers(string $operation, array $input, int $count): array
{
    $workers = [];
    $payload = json_encode([$operation, $input], JSON_THROW_ON_ERROR) . "\n";
    try {
        for ($i = 0; $i < $count; ++$i) {
            $process = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', __FILE__],
                [['pipe', 'r'], ['pipe', 'w']], $pipes);
            if (!is_resource($process)) {
                throw new RuntimeException('Could not start browser security test worker.');
            }
            $workers[] = [$process, $pipes];
            fwrite($pipes[0], $payload);
        }
        foreach ($workers as [, $pipes]) {
            if (fgets($pipes[1]) !== "ready\n") {
                throw new RuntimeException('Browser security test worker failed to initialise.');
            }
        }
        foreach ($workers as [, $pipes]) {
            fwrite($pipes[0], "go\n");
            fclose($pipes[0]);
        }
        $results = [];
        foreach ($workers as [$process, $pipes]) {
            $result = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            if (proc_close($process) !== 0) {
                throw new RuntimeException('Browser security test worker failed.');
            }
            $results[] = json_decode($result, true, flags: JSON_THROW_ON_ERROR);
        }
        return $results;
    } finally {
        foreach ($workers as [$process, $pipes]) {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($process)) {
                proc_close($process);
            }
        }
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    require dirname(__DIR__) . '/vendor/autoload.php';
    [$operation, $input] = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
    echo "ready\n";
    fflush(STDOUT);
    if (fgets(STDIN) !== "go\n") {
        exit(1);
    }
    if ($operation === 'approve') {
        [$settings, $url, $headers, $form] = $input;
        $response = (new App($settings))->handle(new ServerRequest('POST', $url, $headers, http_build_query($form)));
        echo json_encode($response->getStatusCode(), JSON_THROW_ON_ERROR);
    } elseif ($operation === 'reserve') {
        [$root, $handle, $peer, $now] = $input;
        $store = new OAuthStore($root, static fn (): int => $now);
        echo json_encode($store->reserveLoginAttempt($handle, $peer), JSON_THROW_ON_ERROR);
    } elseif ($operation === 'consume') {
        [$root, $session] = $input;
        $store = new ApprovalStore($root);
        echo json_encode($store->consumeSession($session['handle'], $session['csrf']) !== null, JSON_THROW_ON_ERROR);
    } else {
        exit(1);
    }
}
