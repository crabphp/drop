<?php

declare(strict_types=1);

// Isolated browser fixture. No .env credentials are used: the bucket is the fake one in r2.mjs, on this machine.
// Only uses the disposable storage/browser-test.sqlite database; never use this entrypoint in production.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Crab\Contracts\Database\Migrator;
use Crab\Contracts\HttpClient\Client as ClientContract;
use Crab\HttpClient\Client;
use Crab\HttpClient\FakeClient;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

if (getenv('DB_DATABASE') !== dirname(__DIR__, 2) . '/storage/browser-test.sqlite') {
    fwrite(STDERR, "Browser fixture requires the absolute path to storage/browser-test.sqlite as DB_DATABASE.\n");
    exit(1);
}
foreach (['R2_ACCOUNT_ID' => str_repeat('b', 32), 'R2_BUCKET' => 'drop', 'R2_ACCESS_KEY_ID' => 'fake-access-key', 'R2_SECRET_ACCESS_KEY' => 'fake-secret-key',
    'MAX_FILE_BYTES' => '12000000000', 'MAX_STORED_BYTES' => '53687091200'] as $name => $value) {
    putenv("{$name}={$value}");
    $_ENV[$name] = $_SERVER[$name] = $value;
}

$app = require dirname(__DIR__, 2) . '/app.php';
$app->container->get(Migrator::class)->run();
$local = new Client();
// Every request to the bucket goes to the fake one instead; anything else has no reply and fails.
$app->container->instance(ClientContract::class, new FakeClient([
    'https://' . str_repeat('b', 32) . '.r2.cloudflarestorage.com/*' => static fn(RequestInterface $request): ResponseInterface => $local->request(
        $request->getMethod(),
        'http://127.0.0.1:8097' . $request->getUri()->getPath() . '?' . $request->getUri()->getQuery(),
        headers: array_diff_key(array_change_key_case($request->getHeaders()), ['host' => true, 'content-length' => true]),
        body: (string) $request->getBody(),
        decode: false,
    ),
]));
exit($app->console->run(['start', '--single', '--address=tcp://127.0.0.1:8096']));
