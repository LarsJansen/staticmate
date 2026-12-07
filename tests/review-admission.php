<?php
declare(strict_types=1);

namespace StaticMate;

use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;

function checkReviewAdmission(App $app, string $stateDir, string $reviewBase): void
{
    $store = new ApprovalStore($stateDir);
    $manifest = ['type' => 'publication', 'publicationId' => bin2hex(random_bytes(16)),
        'files' => [['beforeBlob' => null, 'afterBlob' => bin2hex(random_bytes(16))]]];
    // An unavailable blob makes any attempt to load the frozen content return 404.
    $id = $store->createRequest($manifest, [])['id'];
    $limitedPeer = '192.0.2.11';
    for ($i = 0; $i < 20; ++$i) {
        check($store->createSession($id, $limitedPeer) !== null, 'Fixture fills one peer’s approval session budget');
    }
    $get = static fn (string $requestId, string $peer): ResponseInterface => $app->handle(new ServerRequest(
        'GET', "$reviewBase/$requestId", serverParams: ['REMOTE_ADDR' => $peer],
    ));
    $limited = $get($id, $limitedPeer);
    check($limited->getStatusCode() === 429 && $limited->getHeaderLine('Retry-After') === '900'
        && !$limited->hasHeader('Set-Cookie'), 'Admission rejects a capped peer before loading frozen content');
    check($get($id, '192.0.2.12')->getStatusCode() === 404, 'An admitted review still checks frozen content');
    check($get(bin2hex(random_bytes(16)), $limitedPeer)->getStatusCode() === 404,
        'An unknown request returns 404 even to a capped peer');

    $expiredStore = new ApprovalStore($stateDir, static fn (): int => time() - 3600);
    $expiredId = $expiredStore->createRequest($manifest, [])['id'];
    $expired = $get($expiredId, $limitedPeer);
    check($expired->getStatusCode() === 200 && str_contains((string) $expired->getBody(), '<h1>Stale</h1>')
        && !$expired->hasHeader('Set-Cookie'), 'An expired request shows its status without a session or frozen content');

    $store->transition($id, 'pending', 'executing');
    check($get($id, $limitedPeer)->getStatusCode() === 429, 'An executing review still requires admission for recovery');
    $store->transition($id, 'executing', 'published');
    $completed = $get($id, $limitedPeer);
    check($completed->getStatusCode() === 200 && str_contains((string) $completed->getBody(), '<h1>Published</h1>')
        && !$completed->hasHeader('Set-Cookie'), 'A completed request shows its result without a session or frozen content');
    echo "PASS approval review admission before frozen content and terminal status handling\n";
}
